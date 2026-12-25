ALTER TABLE cna_campaigns ADD COLUMN IF NOT EXISTS commander_roster JSONB NOT NULL DEFAULT '{}'::jsonb;
ALTER TABLE cna_campaigns ADD COLUMN IF NOT EXISTS council_progress JSONB NOT NULL DEFAULT '{}'::jsonb;

CREATE TABLE IF NOT EXISTS cna_ai_credibility (
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    side TEXT NOT NULL, role TEXT NOT NULL,
    score DOUBLE PRECISION NOT NULL DEFAULT 50.0,
    hits INT NOT NULL DEFAULT 0, misses INT NOT NULL DEFAULT 0,
    last_reason TEXT NOT NULL DEFAULT '', updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (campaign_id, side, role)
);
CREATE INDEX IF NOT EXISTS cna_credibility_side ON cna_ai_credibility (campaign_id, side);

CREATE TABLE IF NOT EXISTS cna_ai_sector_threats (
    campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE,
    side TEXT NOT NULL, hex TEXT NOT NULL,
    threat_score DOUBLE PRECISION NOT NULL DEFAULT 0.0,
    losses INT NOT NULL DEFAULT 0, enemy_kills INT NOT NULL DEFAULT 0,
    last_turn INT NOT NULL DEFAULT 1, note TEXT NOT NULL DEFAULT '',
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (campaign_id, side, hex)
);
CREATE INDEX IF NOT EXISTS cna_sector_threats_side ON cna_ai_sector_threats (campaign_id, side);
