
CREATE TABLE IF NOT EXISTS hok_episodes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  started_at DATETIME NOT NULL, ended_at DATETIME NOT NULL,
  mode VARCHAR(16), steps INT DEFAULT 0, ok INT DEFAULT 0, fail INT DEFAULT 0,
  attacks INT DEFAULT 0, skills INT DEFAULT 0, moves INT DEFAULT 0,
  kills INT DEFAULT 0, deaths INT DEFAULT 0,
  avg_fps FLOAT, avg_step_ms FLOAT, min_level TINYINT, max_temp FLOAT,
  note VARCHAR(255),
  KEY idx_end (ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS hok_metrics (
  ts DATETIME NOT NULL, fps FLOAT, step_ms FLOAT,
  scene VARCHAR(24), action VARCHAR(64), step_no INT,
  running TINYINT DEFAULT 0,
  KEY idx_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS hok_device (
  ts DATETIME NOT NULL, level TINYINT, charging TINYINT,
  temp FLOAT, voltage FLOAT, cur_ma INT,
  pkg VARCHAR(64), ssid VARCHAR(48), rssi TINYINT, storage_pct TINYINT,
  KEY idx_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS hok_events (
  ts DATETIME NOT NULL, kind VARCHAR(24), detail TEXT,
  KEY idx_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
