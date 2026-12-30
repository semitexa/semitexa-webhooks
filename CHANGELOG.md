# Changelog

Changes to `semitexa/webhooks` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins after 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## Unreleased

### Fixed
- A webhook received inside a transaction of your own could be lost. When the transaction rolled back, the key that guards against replays stayed, and the sender's next try of the same request was ignored as a copy. The key goes with the transaction now. So does the reset of an outgoing delivery for another attempt: it stayed after a rollback, and the delivery went out again. This holds for the store in the database, which is the default; a key in Redis (`RedisWebhookReplayStore`) stays as before. An application that receives webhooks outside a transaction sees no change.
