# Conditional native page publication

The optional `content_revision_v2` capability extends the existing HMAC-signed
`POST /wp-json/citecue/v1/content` endpoint. Legacy payloads keep their existing
behavior. The versioned contract accepts WordPress Pages only and never accepts
`force`. WordPress Maximum status remains authoritative.

```json
{
  "external_id": "optimized_page_123",
  "operation_id": "autopilot_draft_123",
  "command_id": "publish_1",
  "expected_revision": null,
  "managed_revision": "revision_1",
  "type": "page",
  "status": "publish",
  "title": "An answer",
  "content": "<p>The answer.</p>",
  "source": "citecue_autofix:optimized_page_123"
}
```

Identity/revision tokens are 1–128 ASCII letters, numbers, colon, underscore,
dot or hyphen; `--` is rejected. External IDs are validated without lossy
sanitization. A missing `action` means `upsert`. Initial creation requires
`expected_revision: null` and an absent external ID. Later upserts require the
current managed revision and a distinct command and resulting revision. A capped
Draft/Pending page can be promoted with the same operation, external ID and post
ID after the setting permits it. An editor save, even with identical bytes,
revokes ownership. Trashed and permanently deleted copies cannot be recreated.

`action: "undo"` needs the same identity and current expected revision plus a
new command/revision. It restores Draft because this contract only creates new
operation-owned pages; it cannot adopt or modify an unrelated existing page.
It does not delete the page body. Undo still requires enabled signed ingest.

An identical command returns its durable original receipt, including its original
HTTP status. A changed payload reusing a command returns 409
`citecue_command_conflict`. A replay receipt is historical write evidence, not
current public evidence. Receipts and operation bindings are non-autoloaded
options retained for safe replay, including after deletion of the page.

`action: "observe"` is read-only and needs `external_id`, `operation_id` and
`command_id`; no content or revision fields are required. It returns current
`post_id`, `status`, canonical `permalink`, `seq`, `external_id`, `operation_id`,
the observation's `command_id`, `managed_revision` and `ownership_valid`.
Writes return those fields plus `created`/`updated`. An owner-edited page returns
its current status with `ownership_valid: false`; a trashed page is observable
as `status: "trash"`. An observation opens no transaction and takes no row
locks. It holds the external-ID lock for its few reads, so an editor's save of
that page at the same moment waits for them. Status callbacks add the original operation, last applied
command, managed revision and ownership validity to the existing report.

Errors distinguish:

- 400 `citecue_invalid_operation`: an identity token is missing or malformed,
  the action is not one of `upsert`/`undo`/`observe`, or `force` was sent.
- 400 `citecue_invalid_revision`: a write without a well-formed
  `managed_revision` and `expected_revision` pair.
- 400 `citecue_page_required`: an upsert whose `type` is not `page`.
- 404 `citecue_publication_absent`: external ID has never been bound here.
- 409 `citecue_operation_conflict`: another operation owns the external ID, or
  this operation was already bound to another external ID.
- 409 `citecue_command_conflict`: a command ID was reused with a changed
  payload.
- 409 `citecue_external_id_conflict`: more than one page here carries that
  external ID, so no single destination can be identified.
- 409 `citecue_revision_conflict`: stale revision or owner save.
- 410 `citecue_publication_deleted`: an operation's previously bound page no
  longer exists (including an unrelated replacement under that external ID).
- 410 `citecue_trashed`: a write targeted a trashed page.
- 503 `citecue_publication_busy`: another writer holds the destination lock, or
  the database offers no advisory lock (some clusters refuse `GET_LOCK`). An
  ordinary push returns it only for the first reason.
- 503 `citecue_transactional_storage_required`: a **write** found the
  post/options/meta tables not on InnoDB. The plugin refuses unsafe expanded
  writes. Observations never return it.
- 503 `citecue_transaction_failed`: the database refused to begin or commit the
  write, the page's ownership record could not be stored, or the database
  connection was lost before the commit. No receipt was stored, so the same
  command can be retried. After a connection lost halfway the retry can answer
  `citecue_revision_conflict`; observe the page to see what it holds.

`POST /wp-json/citecue/v1/capabilities` uses the same fresh HMAC and enabled-ingest
permission check. It returns current flat boolean capabilities, including
`content_revision_v2` and `publish_live`, plus `maximum_status` and `site_url`.
This bound authenticated read can discover Maximum status changes without a new
connection or a Publish click. Ingest off returns 403. The public health endpoint
never grants publication authority.

On an anonymous, non-preview, public singular page render, the content filter
appends `<!-- citecue-publication:OPERATION:REVISION:POST_ID -->` only while the
stored source and status still match the operation. No marker is emitted for
an editor preview, password-protected response or owner-edited copy. Consumers
must verify this marker **and the intended article** at the canonical human
permalink; a successful push or callback is not public-delivery evidence.

Conditional and legacy writers hold a shared per-site, case-normalized external-ID
MySQL advisory lock across lookup and write. Conditional writers also read the
current consent and Maximum status under a shared lock on the settings row;
concurrent publications may share that lock while settings changes wait for the
write to complete. The conditional writer first takes a lock on its operation ID, so one
operation cannot create two pages, and holds both locks across the revision
check and transaction; an observation holds the external-ID lock alone. Page and
metadata reads inside the transaction are not added to the object cache, and the
page's caches are purged again after the commit. A write rolled
back after it began applying discards the object cache, because the cache may
hold rows the rollback removed; a conflict decided on reads alone leaves it
untouched. Ordinary WordPress saves take the same lock before their
write and invalidate ownership first. Where the database offers no advisory lock,
conditional commands are refused, while ordinary pushes and WordPress saves go
ahead without it and still invalidate ownership. InnoDB commits the page, ownership,
operation binding and command receipt together. Direct SQL writes by third-party
plugins are outside WordPress save hooks; source/status fingerprints conservatively
reject changed data, but integrations must use WordPress APIs to attribute an
identical-byte owner save.
