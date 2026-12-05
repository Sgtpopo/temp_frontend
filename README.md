# PUP-SPOT (Hardened Build)

Campus Lost & Found application with hardened PHP API protections and sanitized Student and Staff interfaces.

## Setup

1. Create a PostgreSQL database and run \sql/lostandfounddb_script.sql\.
2. Replace placeholders in \sql/lostandfounddb_role_creation_sample_script.sql\ with private database passwords and execute it as a PostgreSQL administrator.
3. Copy \.env.example\ to \.env\ and configure database credentials, optional notification settings, and \SEMANTIC_SERVICE_URL\.
4. Provision your initial administrator account locally (keep \APP_DEBUG=false\ in production and restrict staff access to trusted private networks or loopback).
5. Start the semantic service (\semantic_service/main.py\) and serve \public/\ behind HTTPS.

## Interfaces

- Student Portal: \/temp-student.html\
- Staff Console: \/temp-admin.html\ (restricted to private/loopback networks unless configured via \ADMIN_ALLOWED_IPS\)