CREATE TABLE users (
	id INTEGER PRIMARY KEY NOT NULL,
	login TEXT NOT NULL,
	password TEXT NOT NULL,
	quota INTEGER NULL,
	is_admin INTEGER NOT NULL DEFAULT 0,
	session_id TEXT NULL
);

CREATE UNIQUE INDEX users_login ON users(login);
CREATE UNIQUE INDEX users_session_id ON users (session_id);

CREATE TABLE locks (
	user INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
	uri TEXT NOT NULL,
	token TEXT NOT NULL,
	scope TEXT NOT NULL,
	expiry TEXT NOT NULL
);

CREATE INDEX locks_uri ON locks (user, uri);

CREATE UNIQUE INDEX locks_unique ON locks (user, uri, token);

CREATE TABLE app_sessions (
	user INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
	token TEXT NULL, -- Temporary token, exchanged for an app password
	user_agent TEXT NULL,
	password TEXT NULL,
	expiry TEXT NOT NULL
);

CREATE INDEX app_sessions_idx ON app_sessions (user);
CREATE UNIQUE INDEX app_sessions_token ON app_sessions (token);

-- Files properties stored using PROPPATCH
-- We are not using this currently, this is just to get test coverage from litmus
CREATE TABLE properties (
	user INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
	uri TEXT NOT NULL,
	name TEXT NOT NULL,
	attributes TEXT NULL,
	xml TEXT NULL
);

CREATE UNIQUE INDEX properties_unique ON properties (user, uri, name);

CREATE TABLE files (
	id INTEGER PRIMARY KEY NOT NULL,
	user INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
	path TEXT NOT NULL,
	modified INTEGER NOT NULL,
	size INTEGER NOT NULL
);

CREATE UNIQUE INDEX files_path ON files (user, path);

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
