CREATE TABLE IF NOT EXISTS system_logs (
  id BIGSERIAL PRIMARY KEY,
  level VARCHAR(10) NOT NULL CHECK (level IN ('info','warning','error')),
  event VARCHAR(100) NOT NULL,
  message TEXT NOT NULL,
  user_id INT REFERENCES users(id) ON DELETE SET NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now());
CREATE INDEX IF NOT EXISTS idx_system_logs_created_at ON system_logs (created_at DESC, id DESC);
