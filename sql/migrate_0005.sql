CREATE TABLE shares (
	id INTEGER PRIMARY KEY NOT NULL,
	hash TEXT NOT NULL,
	file INTEGER NULL REFERENCES files(id) ON DELETE CASCADE,
	path TEXT NULL,
	user INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
	permissions TEXT NOT NULL,
	expiry INTEGER NULL,
	password TEXT NULL
);

CREATE UNIQUE INDEX shares_hash ON shares (hash);
CREATE INDEX shares_user ON shares (user);
CREATE INDEX shares_file ON shares (file);
CREATE INDEX shares_path ON shares (path);
CREATE INDEX shares_expiry ON shares (expiry);
