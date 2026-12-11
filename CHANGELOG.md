Changelog
=========

## 1.3.2 (2026-12-11)

### Security

- The `sort_by` and `sort_order` parameters of the index page are now validated before they are used in the
  list query. `sort_by` must be a sortable column of the grid or the configured default sort field;
  `sort_order` must be `ASC` or `DESC`. Other values fall back to the default sort. Upgrading is strongly
  recommended.

### Upgrade notes

- Links that sort on fields which are not a sortable grid column now fall back to the default sort.
  Override `getSortFields()` in your controller to allow such fields (see `controller.md`).
- Sort parameters are read from route attributes and the query string, no longer from a POST body.
- Controllers that override `indexAction()` and read the sort parameters themselves are not covered by
  this fix and must validate them in the same way.
