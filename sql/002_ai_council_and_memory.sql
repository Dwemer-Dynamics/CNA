-- Campaign for North Africa (1940-43) — AI Council, Decision Audit & Persistent Memory Schema
-- Additive, idempotent migration (safe to re-run).

CREATE TABLE IF NOT EXISTS cna_ai_councils (
    id BIGSERIAL PRIMARY KEY,
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    seq BIGINT NOT NULL DEFAULT 0,
    turn INT NOT NULL,
    opstage INT NOT NULL,
    phase TEXT NOT NULL DEFAULT '',
    side TEXT NOT NULL,
    reason TEXT NOT NULL DEFAULT 'game_turn_start',
    rounds_count INT NOT NULL DEFAULT 1,
    disputes_count INT NOT NULL DEFAULT 0,
    consensus_posture TEXT,
    summary TEXT NOT NULL DEFAULT '',
    transcript_json JSONB NOT NULL DEFAULT '[]'::jsonb,
    latency_ms INT NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cna_ai_decisions (
    id BIGSERIAL PRIMARY KEY,
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    seq BIGINT NOT NULL DEFAULT 0,
    turn INT NOT NULL,
    opstage INT NOT NULL,
    phase TEXT NOT NULL,
    side TEXT NOT NULL,
    role TEXT NOT NULL,
    decision_key TEXT NOT NULL,
    baseline_id TEXT NOT NULL,
    chosen_id TEXT NOT NULL,
    source TEXT NOT NULL DEFAULT 'baseline',
    confidence DOUBLE PRECISION,
    reason TEXT,
    rationale TEXT,
    candidates_json JSONB NOT NULL DEFAULT '[]'::jsonb,
    provider TEXT,
    model TEXT,
    latency_ms INT NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cna_ai_memory (
    id BIGSERIAL PRIMARY KEY,
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    seq BIGINT NOT NULL DEFAULT 0,
    side TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'cinc',
    turn INT NOT NULL,
    opstage INT NOT NULL DEFAULT 1,
    kind TEXT NOT NULL DEFAULT 'aar_lesson',
    sector_hex TEXT,
    importance SMALLINT NOT NULL DEFAULT 50,
    summary TEXT NOT NULL,
    tags JSONB NOT NULL DEFAULT '[]'::jsonb,
    metadata_json JSONB NOT NULL DEFAULT '{}'::jsonb,
    tsv TSVECTOR GENERATED ALWAYS AS (
        to_tsvector('english', coalesce(summary, '') || ' ' || coalesce(sector_hex, '') || ' ' || coalesce(kind, ''))
    ) STORED,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_cna_ai_councils_campaign_side_turn_id
    ON cna_ai_councils (campaign_id, side, turn DESC, id DESC);

CREATE INDEX IF NOT EXISTS idx_cna_ai_decisions_campaign_side_turn_id
    ON cna_ai_decisions (campaign_id, side, turn DESC, id DESC);

CREATE INDEX IF NOT EXISTS idx_cna_ai_memory_campaign_side_turn_id
    ON cna_ai_memory (campaign_id, side, turn DESC, id DESC);

CREATE INDEX IF NOT EXISTS idx_cna_ai_memory_tsv
    ON cna_ai_memory USING GIN (tsv);
