<?php

/**
 * Thrown when the semantic matching service cannot produce a score.
 *
 * Matching depends on the service, so callers surface this as HTTP 503
 * instead of silently using a different algorithm.
 */
class SemanticMatchException extends RuntimeException {
}
