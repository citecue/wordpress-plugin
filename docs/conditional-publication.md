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

## Conditional Page delivery

A signed capability response containing `page_delivery_v1: true` enables
`POST /wp-json/citecue/v1/page-delivery`. Sign the exact JSON body with
the same timestamp and HMAC as content ingest. Sign each retry afresh.
This route applies only to Pages. Never send these commands to an older
content or move route. Existing explicit moves and v2 operations remain
available under their original contracts.

All actions require `site_url` matching the WordPress home URL including its
installation path, `external_id` for the CiteCue source, `command_id` and
`operation_id`. Use the original managed operation ID or JSON null for
a legacy copy. Use the same token format as v2. Each distinct write needs
a new command ID. The following example moves an existing managed draft.

```json
{
  "site_url": "https://example.org/wp/",
  "external_id": "optimized_page_123",
  "operation_id": "autopilot_draft_123",
  "command_id": "move_1",
  "action": "move_private",
  "expected_post_id": 44,
  "expected_status": "draft",
  "expected_revision": "revision_1",
  "expected_parent_path": "",
  "parent_path": "articles",
  "slug": "product-guide"
}
```

- `observe` reads current state and looks up the named command. It never
  cancels a late write. A missing Page can still appear later.
- `resolve` uses that same command ID and source. Under the source lock, it
  returns the existing outcome or records a cancellation before releasing
  the lock. A delayed request then sees that cancellation and cannot write.
- `move_private` requires a draft, pending or private Page and exact observed
  post ID, status, revision and parent. The slug and destination folder are
  bare segments, with an empty parent for root. The move preserves status
  and managed revision. Pass the new snapshot into any subsequent update.
- `upsert` requires `type: "page"`, title, content and a requested status
  of draft or publish. It accepts source, excerpt and meta_description.
  On creation all four expected fields must be explicitly null. Only creation
  accepts a slug or parent_path. An existing Page requires all four observed
  values. A managed upsert requires a fresh `managed_revision`. A legacy
  Page stays legacy and uses a fingerprint as its opaque revision. Legacy
  data must carry the exact external ID and an unchanged stored content
  hash. Managed copies must also retain their valid ownership and binding.
  Maximum status still applies. No action accepts `force`.

The response includes `site_url`, `external_id`, `command_id`, `outcome`,
nullable `reason`, nullable `receipt` and nullable `current`. A receipt records
the original applied snapshot. Current is a fresh read and is null when
the source has no copy. Each snapshot contains `post_id` (number), `status`,
`operation_id`, `managed_revision`, `ownership_valid`, `parent_path`, `slug`,
`permalink`, `edit_link`, `seq` and `redirect_paths`. Parent paths exclude
the install prefix. Historical paths include it, begin with a slash and
omit the trailing slash. Only unambiguous redirect associations are included.
Each path resolves to the current post ID, so two moves need no redirect
chain. A draft's future address is a proposal. A published permalink may
use a query string or be missing. Verify current state and the connected
site before exposing a public URL.

| HTTP | Outcome | Meaning |
| --- | --- | --- |
| 200 | applied | This command committed. Only current state establishes present visibility. |
| 200 | unknown | Observation found no receipt. Keep the write outstanding. |
| 200 | cancelled | Resolution permanently blocked this command before it applied. |
| 409 | refused | A folder or slug conflict left the child and redirects unchanged. The reason is `folder_conflict` or `slug_taken`. |
| 409 | denied | Identity, ownership, revision, status or parent failed a precondition. Do not select another destination. |

A changed write reusing a command ID returns a command conflict. A generic
error, lost reply or failed transaction supplies no terminal evidence.
Reconcile the same command through the original site before attempting
another mutation. The plugin keeps non-autoloaded command records in the
site's options table. InnoDB and the shared source and destination locks
protect the mutation, redirect metadata, revision claims and receipt.
