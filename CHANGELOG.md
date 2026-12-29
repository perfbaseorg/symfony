# Changelog

## 1.6.0 (2026-12-29)

### Added

- Buffered sending: `perfbase.sending.mode` `database` or `file` saves finished
  traces and `perfbase:sync` sends them in bulk. `sync` stays the default and
  behaves as before.
- Commands `perfbase:sync`, `perfbase:clear` and `perfbase:setup`.
- Command `perfbase:show` prints what a trace holds without sending it.
- Requires `perfbase/php-sdk` `^1.11`. With the default flags, the list of running programs is no longer recorded, and the description of the server has a flag of its own, `TrackHost`, which is on.
- A `perfbase` schedule when `symfony/scheduler` is installed.
