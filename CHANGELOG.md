# Changelog

## 1.7.0 (2026-12-31)

### Changed

- `user_id` is now the id of the user, from the public `getId()` of your user
  class, and no longer the user identifier, which is often an e-mail address.
  Without an id it is still the user identifier, but never an e-mail address.

### Fixed

- `api_url`, `proxy`, `sample_rate`, `timeout`, `flags` and
  `sending.database.table` can come from environment variables. They stopped the
  container build before.
- `%env(default::...)%` works on Symfony 5.4 too, and a variable that is not set
  no longer breaks the application.
- An empty environment variable gives the default of the option.
- A wrong or missing environment variable is logged and switches profiling off.
  It no longer stops the application.
- Wrong numbers under `sending` are logged instead of being ignored.

## 1.6.0 (2026-12-29)

### Added

- Buffered sending: `perfbase.sending.mode` `database` or `file` saves finished
  traces and `perfbase:sync` sends them in bulk. `sync` stays the default and
  behaves as before.
- Commands `perfbase:sync`, `perfbase:clear` and `perfbase:setup`.
- Command `perfbase:show` prints what a trace holds without sending it.
- Requires `perfbase/php-sdk` `^1.11`. With the default flags, the list of running programs is no longer recorded, and the description of the server has a flag of its own, `TrackHost`, which is on.
- A `perfbase` schedule when `symfony/scheduler` is installed.
