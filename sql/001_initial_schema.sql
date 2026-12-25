-- Campaign for North Africa (1940-43) — Initial PostgreSQL Schema
-- Idempotent migration (safe to re-run).

CREATE TABLE IF NOT EXISTS cna_schema_migrations (
    version TEXT PRIMARY KEY,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cna_campaigns (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    scenario_id TEXT NOT NULL,
    mode TEXT NOT NULL,
    human_side TEXT,
    human_roles JSONB NOT NULL DEFAULT '[]'::jsonb,
    fow_tainted BOOLEAN NOT NULL DEFAULT FALSE,
    parent_campaign_id TEXT,
    branch_seq BIGINT,
    turn INT NOT NULL,
    opstage INT NOT NULL,
    phase TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'paused',
    auto_run BOOLEAN NOT NULL DEFAULT FALSE,
    speed_ms INT NOT NULL DEFAULT 1500,
    seed BIGINT NOT NULL,
    state_json JSONB NOT NULL,
    ai_config JSONB NOT NULL DEFAULT '{}'::jsonb,
    seq BIGINT NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cna_events (
    id BIGSERIAL PRIMARY KEY,
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    seq BIGINT NOT NULL,
    turn INT NOT NULL,
    opstage INT NOT NULL,
    phase TEXT NOT NULL,
    category TEXT NOT NULL,
    actor TEXT NOT NULL,
    rule_ref TEXT,
    summary TEXT NOT NULL,
    cause TEXT,
    prev_value JSONB,
    next_value JSONB,
    payload JSONB NOT NULL DEFAULT '{}'::jsonb,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cna_checkpoints (
    id BIGSERIAL PRIMARY KEY,
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    seq BIGINT NOT NULL,
    turn INT NOT NULL,
    opstage INT NOT NULL,
    phase TEXT NOT NULL,
    kind TEXT NOT NULL,
    label TEXT,
    state_json JSONB NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cna_ai_messages (
    id BIGSERIAL PRIMARY KEY,
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    seq BIGINT NOT NULL,
    turn INT NOT NULL,
    opstage INT NOT NULL,
    phase TEXT NOT NULL,
    side TEXT NOT NULL,
    role TEXT NOT NULL,
    recipient TEXT,
    kind TEXT NOT NULL,
    content TEXT NOT NULL,
    structured_json JSONB NOT NULL DEFAULT '{}'::jsonb,
    provider TEXT,
    model TEXT,
    latency_ms INT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cna_ai_directives (
    id BIGSERIAL PRIMARY KEY,
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    side TEXT NOT NULL,
    role TEXT NOT NULL,
    turn INT NOT NULL,
    opstage INT NOT NULL,
    priority INT NOT NULL DEFAULT 50,
    objective TEXT NOT NULL,
    target_hexes JSONB NOT NULL DEFAULT '[]'::jsonb,
    directive_json JSONB NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_cna_events_campaign_seq
    ON cna_events (campaign_id, seq);

CREATE INDEX IF NOT EXISTS idx_cna_events_campaign_category_seq
    ON cna_events (campaign_id, category, seq);

CREATE INDEX IF NOT EXISTS idx_cna_checkpoints_campaign_seq
    ON cna_checkpoints (campaign_id, seq);

CREATE INDEX IF NOT EXISTS idx_cna_ai_messages_campaign_side_created
    ON cna_ai_messages (campaign_id, side, created_at);

CREATE INDEX IF NOT EXISTS idx_cna_ai_messages_campaign_seq
    ON cna_ai_messages (campaign_id, seq);

CREATE INDEX IF NOT EXISTS idx_cna_ai_directives_campaign_side_active
    ON cna_ai_directives (campaign_id, side, active);

CREATE INDEX IF NOT EXISTS idx_cna_campaigns_auto_run_status
    ON cna_campaigns (auto_run, status);
