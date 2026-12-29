# Changelog

## Unreleased

### Added

- Buffered sending: `perfbase.sending.mode` `database` or `file` saves finished
  traces and `perfbase:sync` sends them in bulk. `sync` stays the default and
  behaves as before.
- Commands `perfbase:sync`, `perfbase:clear` and `perfbase:setup`.
- A `perfbase` schedule when `symfony/scheduler` is installed.
