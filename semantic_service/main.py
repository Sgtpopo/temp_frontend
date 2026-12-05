"""
PUP-SPOT semantic matching service.

Loads intfloat/multilingual-e5-small once at startup and scores a lost
report against a found item. The PHP backend calls POST /score through
SemanticMatchClient and stores the returned value in
potential_matches.semantic_score.

Run locally:
    semantic_service/.venv/bin/python semantic_service/main.py

Endpoints:
    GET  /health -> {"status": "ok", "model": ..., "dimensions": 384}
    POST /score  -> {"score": <0-100>, "components": {...}}

Environment:
    SEMANTIC_HOST          Bind address (default 127.0.0.1)
    SEMANTIC_PORT          Bind port (default 8100)
    SEMANTIC_MODEL         Model name or local path
                           (default intfloat/multilingual-e5-small)
    SEMANTIC_MODEL_CACHE   Optional Hugging Face cache directory
    SEMANTIC_COSINE_FLOOR  Cosine mapped to 0 similarity (default 0.72)
    SEMANTIC_COSINE_CEILING Cosine mapped to 1 similarity (default 0.95)
    SEMANTIC_LOG_SCORES    Print one line per score to the terminal (default 1;
                           set 0 to silence)

The service never logs report or item text.
"""

import json
import os
import sys
import threading
from collections import OrderedDict
from datetime import date
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import numpy as np
from sentence_transformers import SentenceTransformer

MODEL_NAME = os.getenv("SEMANTIC_MODEL", "intfloat/multilingual-e5-small")
MODEL_CACHE = os.getenv("SEMANTIC_MODEL_CACHE") or None
HOST = os.getenv("SEMANTIC_HOST", "127.0.0.1")
PORT = int(os.getenv("SEMANTIC_PORT", "8100"))
MAX_BODY_BYTES = 64 * 1024
CACHE_ENTRIES = 1024

TEXT_COSINE_FLOOR = float(os.getenv("SEMANTIC_COSINE_FLOOR", "0.72"))
TEXT_COSINE_CEILING = float(os.getenv("SEMANTIC_COSINE_CEILING", "0.95"))
LOG_SCORES = os.getenv("SEMANTIC_LOG_SCORES", "1") != "0"

FIELD_WEIGHTS = {
    "title": 0.35,
    "description": 0.25,
    "category": 0.15,
    "location": 0.15,
    "date": 0.10,
}
DATE_WINDOW_DAYS = 30


def _clamp(value, low, high):
    return max(low, min(high, value))


def _calibrate_cosine(cosine):
    """Map an E5 cosine value onto 0..1 so the 60 point threshold behaves."""
    if TEXT_COSINE_CEILING <= TEXT_COSINE_FLOOR:
        return _clamp(cosine, 0.0, 1.0)
    return _clamp(
        (cosine - TEXT_COSINE_FLOOR) / (TEXT_COSINE_CEILING - TEXT_COSINE_FLOOR),
        0.0,
        1.0,
    )


def _clean_text(value):
    if value is None:
        return ""
    return str(value).strip()


def _compare_date(date_lost, date_found):
    try:
        first = date.fromisoformat(str(date_lost)[:10])
        second = date.fromisoformat(str(date_found)[:10])
    except (TypeError, ValueError):
        return None

    days = abs((first - second).days)
    return max(0.0, 1.0 - (days / DATE_WINDOW_DAYS))


def _to_int(value):
    try:
        return int(str(value).strip())
    except (TypeError, ValueError):
        return None


class EmbeddingStore:
    """Small bounded cache so repeated report text is not re-encoded."""

    def __init__(self, model):
        self._model = model
        self._cache = OrderedDict()
        self._lock = threading.Lock()
        get_dimensions = getattr(model, "get_embedding_dimension", None)
        if get_dimensions is None:
            get_dimensions = model.get_sentence_embedding_dimension
        self.dimensions = int(get_dimensions())

    def _cache_get(self, key):
        with self._lock:
            if key in self._cache:
                self._cache.move_to_end(key)
                return self._cache[key]
        return None

    def _cache_put(self, key, vector):
        with self._lock:
            self._cache[key] = vector
            self._cache.move_to_end(key)
            while len(self._cache) > CACHE_ENTRIES:
                self._cache.popitem(last=False)

    def embed(self, texts):
        """Return normalized embeddings for a list of prefixed texts."""
        results = [None] * len(texts)
        pending = []

        for index, text in enumerate(texts):
            if not text:
                results[index] = None
                continue
            cached = self._cache_get(text)
            if cached is not None:
                results[index] = cached
            else:
                pending.append((index, text))

        if pending:
            with self._lock:
                encoded = self._model.encode(
                    [text for _, text in pending],
                    normalize_embeddings=True,
                    convert_to_numpy=True,
                )
            for (index, text), vector in zip(pending, encoded):
                vector = vector.astype(np.float32, copy=False)
                self._cache_put(text, vector)
                results[index] = vector

        return results


class SemanticMatcher:
    def __init__(self, model):
        self.store = EmbeddingStore(model)

    def score(self, lost_report, item):
        components = {}

        text_fields = []
        title_query = _clean_text(lost_report.get("title"))
        title_passage = _clean_text(item.get("title"))
        description_query = _clean_text(lost_report.get("description"))
        description_passage = _clean_text(item.get("description"))

        if title_query and title_passage:
            text_fields.append(("title", "query: " + title_query, "passage: " + title_passage))
        if description_query and description_passage:
            text_fields.append(
                (
                    "description",
                    "query: " + description_query,
                    "passage: " + description_passage,
                )
            )

        texts = []
        for _, query, passage in text_fields:
            texts.extend([query, passage])

        embeddings = self.store.embed(texts) if texts else []

        weighted_total = 0.0
        total_weight = 0.0
        position = 0

        for field, _, _ in text_fields:
            query_vector = embeddings[position]
            passage_vector = embeddings[position + 1]
            position += 2

            cosine = float(np.dot(query_vector, passage_vector))
            similarity = _calibrate_cosine(cosine)
            components[field] = round(similarity * 100, 2)

            weight = FIELD_WEIGHTS[field]
            weighted_total += similarity * weight
            total_weight += weight

        category_lost = _to_int(lost_report.get("category_id"))
        category_found = _to_int(item.get("category_id"))
        if category_lost is not None and category_found is not None:
            similarity = 1.0 if category_lost == category_found else 0.0
            components["category"] = round(similarity * 100, 2)
            weight = FIELD_WEIGHTS["category"]
            weighted_total += similarity * weight
            total_weight += weight

        location_lost = _to_int(lost_report.get("location_id"))
        location_found = _to_int(item.get("location_id"))
        if location_lost is not None and location_found is not None:
            similarity = 1.0 if location_lost == location_found else 0.0
            components["location"] = round(similarity * 100, 2)
            weight = FIELD_WEIGHTS["location"]
            weighted_total += similarity * weight
            total_weight += weight

        if lost_report.get("date_lost") and item.get("date_found"):
            similarity = _compare_date(lost_report["date_lost"], item["date_found"])
            if similarity is not None:
                components["date"] = round(similarity * 100, 2)
                weight = FIELD_WEIGHTS["date"]
                weighted_total += similarity * weight
                total_weight += weight

        if total_weight == 0:
            return {"score": 0.0, "components": components}

        score = _clamp((weighted_total / total_weight) * 100, 0.0, 100.0)
        return {"score": round(score, 2), "components": components}


def _validate_payload(payload):
    if not isinstance(payload, dict):
        return "Body must be a JSON object."

    lost_report = payload.get("lost_report")
    item = payload.get("item")

    if not isinstance(lost_report, dict):
        return "lost_report must be an object."
    if not isinstance(item, dict):
        return "item must be an object."

    for side in (lost_report, item):
        for field in ("title", "description"):
            value = side.get(field, "")
            if value is not None and not isinstance(value, str):
                return f"{field} must be a string."

    for side in (lost_report, item):
        for field in ("category_id", "location_id"):
            value = side.get(field)
            if value is None:
                continue
            if isinstance(value, bool) or not isinstance(value, (int, str)):
                return f"{field} must be a number or null."
            if _to_int(value) is None:
                return f"{field} must be a number or null."

    for field in ("date_lost", "date_found"):
        for side in (lost_report, item):
            value = side.get(field)
            if value is not None and not isinstance(value, str):
                return f"{field} must be a date string."

    return None


class SemanticMatchHandler(BaseHTTPRequestHandler):
    matcher = None
    model_name = MODEL_NAME

    def do_GET(self):
        if self.path == "/health":
            self._send_json(
                200,
                {
                    "status": "ok",
                    "model": self.model_name,
                    "dimensions": self.matcher.store.dimensions,
                },
            )
            return

        self._send_json(404, {"message": "Endpoint not found."})

    def do_POST(self):
        if self.path != "/score":
            self._send_json(404, {"message": "Endpoint not found."})
            return

        try:
            content_length = int(self.headers.get("Content-Length", ""))
        except ValueError:
            self._send_json(400, {"message": "Missing or invalid Content-Length."})
            return

        if content_length <= 0 or content_length > MAX_BODY_BYTES:
            self._send_json(400, {"message": "Request body size is invalid."})
            return

        raw_body = self.rfile.read(content_length)

        try:
            payload = json.loads(raw_body)
        except json.JSONDecodeError:
            self._send_json(400, {"message": "Invalid JSON body."})
            return

        error = _validate_payload(payload)
        if error is not None:
            self._send_json(400, {"message": error})
            return

        try:
            result = self.matcher.score(payload["lost_report"], payload["item"])
        except Exception as error:
            print(
                f"Scoring failed: {type(error).__name__}",
                file=sys.stderr,
                flush=True,
            )
            self._send_json(500, {"message": "Failed to score the match."})
            return

        if LOG_SCORES:
            components = result.get("components", {})
            parts = " ".join(
                f"{name}={value:.2f}" for name, value in components.items()
            )
            print(f"[score] {result['score']:.2f} {parts}".rstrip(), flush=True)

        self._send_json(200, result)

    def _send_json(self, status, body):
        encoded = json.dumps(body).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(encoded)))
        self.end_headers()
        self.wfile.write(encoded)

    def log_message(self, format, *args):
        # Request line only; report and item text never reach the log.
        super().log_message(format, *args)


def main():
    print(f"Loading {MODEL_NAME} ...", flush=True)
    model = SentenceTransformer(MODEL_NAME, cache_folder=MODEL_CACHE)
    matcher = SemanticMatcher(model)

    # Warm the model so the first real request is not charged the startup cost.
    matcher.store.embed(["query: warmup", "passage: warmup"])

    SemanticMatchHandler.matcher = matcher
    SemanticMatchHandler.model_name = MODEL_NAME

    server = ThreadingHTTPServer((HOST, PORT), SemanticMatchHandler)
    print(
        f"Semantic matching service listening on http://{HOST}:{PORT} "
        f"({matcher.store.dimensions} dimensions)",
        flush=True,
    )

    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    sys.exit(main())
