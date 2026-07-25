CREATE TABLE push_subscription (
	id INTEGER PRIMARY KEY,
	endpoint TEXT NOT NULL UNIQUE,
	p256dh TEXT NOT NULL,
	auth TEXT NOT NULL,
	created_at TEXT NOT NULL
);

CREATE TABLE notification_log (
	id INTEGER PRIMARY KEY,
	service_id INTEGER NOT NULL REFERENCES service (id) ON DELETE CASCADE,
	period_year INTEGER NOT NULL,
	period_month INTEGER NOT NULL CHECK (period_month BETWEEN 1 AND 12),
	sent_at TEXT NOT NULL,
	UNIQUE (service_id, period_year, period_month)
);
