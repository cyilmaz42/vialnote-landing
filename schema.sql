-- Vialnote Landing: Interessenten (Double-Opt-In) und anonyme Feature-Wünsche
CREATE TABLE IF NOT EXISTS subscribers (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  email TEXT NOT NULL UNIQUE,
  status TEXT NOT NULL DEFAULT 'pending',      -- pending | confirmed
  confirm_token TEXT NOT NULL UNIQUE,
  unsub_token TEXT NOT NULL UNIQUE,
  consent_text TEXT NOT NULL,                  -- Wortlaut der Einwilligung (Nachweis Art. 7 DSGVO)
  source TEXT,                                 -- hero | footer
  ip_hash TEXT,                                -- gesalzener Tages-Hash, nur für Missbrauchsschutz
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  confirmed_at TEXT
);
CREATE TABLE IF NOT EXISTS feedback (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  votes TEXT NOT NULL DEFAULT '[]',            -- JSON-Array mit Feature-IDs (max. 3)
  wish TEXT,                                   -- Freitext, max. 1000 Zeichen
  current_tool TEXT,                           -- womit dokumentiert die Person heute
  ip_hash TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_sub_ip ON subscribers(ip_hash, created_at);
CREATE INDEX IF NOT EXISTS idx_fb_ip ON feedback(ip_hash, created_at);
