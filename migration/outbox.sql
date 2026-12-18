-- Opt-in schema for SQLite (3.24+) and PostgreSQL. Apply before using the outbox.
CREATE TABLE queue_outbox (
    id VARCHAR(191) NOT NULL PRIMARY KEY,
    topic VARCHAR(191) NOT NULL,
    payload TEXT NOT NULL,
    available_at BIGINT NOT NULL DEFAULT 0,
    lease_token VARCHAR(32),
    published_at BIGINT
);

CREATE INDEX queue_outbox_pending ON queue_outbox (available_at, id) WHERE published_at IS NULL;

-- Apply on each consumer database that uses IdempotentHandler.
CREATE TABLE queue_outbox_consumed (
    consumer VARCHAR(191) NOT NULL,
    message_id VARCHAR(191) NOT NULL,
    PRIMARY KEY (consumer, message_id)
);
