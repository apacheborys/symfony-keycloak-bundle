# Keycloak events

Keycloak tells your application when users change: a user registers, changes a profile or a password, is
deleted, locked out, or gets new roles or groups. The
[keycloak-event-delivery](https://github.com/apacheborys/keycloak-event-delivery) extension sends each event to
your application signed and retried. If Keycloak is down for longer, or your application misses events, two
commands fetch what is missing. Design: keycloak-cluster TDD-004 and ADR 0015.

The bundle turns each event into a class of the client, such as `UserCreated` or `UserDeleted`, and dispatches it
to your listeners once. The classes and their fields:
[client event docs](https://github.com/apacheborys/keycloak-php-client/blob/main/docs/keycloak-events.md).

## 1. Turn it on

```yaml
# config/packages/keycloak_bridge.yaml
keycloak_bridge:
  events:
    enabled: true
    path: /keycloak/events                     # default
    secrets: ['%env(KEYCLOAK_EVENTS_SECRET)%'] # the same secret as in the extension's realm settings
```

```yaml
# config/routes/keycloak_bridge.yaml
keycloak_bridge_events:
  resource: .
  type: keycloak_bridge_events
```

The route takes `POST` only. Keycloak signs requests itself, so the path needs no login; a firewall in front
of it must let it through:

```yaml
# config/packages/security.yaml
security:
  firewalls:
    keycloak_events:
      pattern: ^/keycloak/events$
      security: false
```

Then point the extension at `https://<your app>/keycloak/events` with the same secret.

## 2. Listen

```php
use Apacheborys\KeycloakPhpClient\Event\UserDeleted;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class DeactivateDeletedUser
{
    public function __invoke(UserDeleted $event): void
    {
        // $event->getRealm(), $event->getUserId(), $event->getOccurredAt(), $event->getOrigin()
    }
}
```

The event dispatcher calls the listeners of the event's own class, so listen to each type you need. Types this
version does not know arrive as `UnknownKeycloakEvent`.

**What the route answers.** 200 with `{"status":"dispatched"}`, or `"duplicate"` for an event it already handled.
401 `signature_<reason>` when the signature is missing, wrong or older than `tolerance`. 400 `malformed_envelope`.
413 for bodies over 64 KiB. 500 `handler_failed` when a listener throws: the extension retries, and the event is
dispatched again. The log has the reason or the exception class and the `X-Keycloak-Event-Id` header, never the
body.

**Once, not twice.** The extension may send an event again, and the catch-up may fetch an event that already
came by webhook. The bundle remembers the realm and id of every event it dispatched, for `dedupe_ttl` seconds
(4 days by default, longer than the extension retries), and drops the repeats. An id is remembered only after
the listeners finished, so a failed event is dispatched again on the next try. Listeners still need to accept
an event twice if the dedupe pool is cleared.

**Slow listeners.** Keycloak waits for none of this: the extension sends from its own queue. Your listeners
still delay the answer, and the extension retries after its timeout. With Messenger, set `messenger_bus` and
the route answers once the event is queued. The id counts as handled once queued; a failing async handler is
retried by Messenger's own retry and failure transport:

```yaml
keycloak_bridge:
  events:
    messenger_bus: messenger.bus.default

framework:
  messenger:
    routing:
      Apacheborys\KeycloakPhpClient\Event\KeycloakEvent: async
```

## 3. Fetch what was missed

### `keycloak:events:catch-up`

Reads Keycloak's stored events and dispatches the ones the application has not seen. Needs Keycloak 26.8 or
newer (older versions give stored events no id; the command says so and points to the reconcile), and the realm
must keep events: *Realm settings → Events → Save events* for user events and *Include representation* for admin
events.

```yaml
keycloak_bridge:
  events:
    catch_up:
      enabled: true
      realm: users                                 # default: client_realm
      client_id: '%env(KEYCLOAK_EVENTS_READER_ID)%'
      client_secret: '%env(KEYCLOAK_EVENTS_READER_SECRET)%'
      cursor_pool: cache.keycloak_events           # default: cache_pool; must persist
```

Give the reader its own confidential client in the realm, with service accounts on, only the
`realm-management` role `view-events`, and on Keycloak 26.8 the default client scope `kc-admin-api`.

The command keeps a cursor per realm. A cache pool that is cleared on deploy loses it, so give it a persistent
pool (Redis, a database) or your own `cursor_store` service (`CatchUpCursorStoreInterface`). The first run needs
a starting point:

```bash
bin/console keycloak:events:catch-up --since=now          # from now on
bin/console keycloak:events:catch-up --since=2026-12-01   # or from a date
bin/console keycloak:events:catch-up --from-start         # or everything Keycloak still keeps
```

After that run it on a schedule without options, for example every 10 minutes (see "On a schedule" below).
`--max-pages=N` stops after N reads of about 500 events; the next run goes on from there. Without a stored cursor
the command fails instead of guessing: if a cursor was stored before, its store was emptied, so also run the
reconcile.

### `keycloak:events:reconcile`

`KeycloakUserReconciled`, `KeycloakUserMissing`, `LocalUserIteratorInterface` and `CatchUpCursorStoreInterface`
live in `Apacheborys\KeycloakBridgeCore\Events\` (keycloak-bridge-core).

Reads every user of the realm and dispatches `KeycloakUserReconciled` (realm and the full `KeycloakUser`) for
each, so a listener can bring the local copy up to date. Works on every supported Keycloak version, uses the
bundle's main client, and is safe to repeat. Run it after the extension was off, after the
catch-up says it cannot help, or now and then as a check.

```bash
bin/console keycloak:events:reconcile [--realm=users] [--since=2026-12-01]
```

`--since` limits it to users created since that date. To find local users that Keycloak no longer has,
implement `LocalUserIteratorInterface` (it yields the Keycloak ids your application stores) and set it:

```yaml
keycloak_bridge:
  events:
    reconcile:
      local_user_iterator: App\Keycloak\LocalUserIds
```

For each id the walk did not see, the command asks Keycloak for that user and dispatches `KeycloakUserMissing`
only when Keycloak answers 404. Ids that are not UUIDs (federated users) are skipped.

### On a schedule

The bundle registers no schedule: the app decides when the jobs run. With Symfony Scheduler
(`symfony/scheduler`, a worker running `bin/console messenger:consume scheduler_default`):

```php
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule]
final class KeycloakSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return new Schedule()
            ->add(RecurringMessage::every('10 minutes', new RunCommandMessage('keycloak:events:catch-up')))
            ->add(RecurringMessage::cron('30 3 * * *', new RunCommandMessage('keycloak:events:reconcile')));
    }
}
```

Or with cron: `*/10 * * * * bin/console keycloak:events:catch-up`.

Each run takes a lock per job and realm, so two runs never read from the same cursor: a run that finds the lock
held prints `Realm demo: another run holds the lock; skipped.` and exits 0. The lock is `symfony/lock`'s
`lock.factory`: install `symfony/lock` and set `framework.lock` (Symfony 8 sets it once the package is installed,
Symfony 7.4 needs it, for example `lock: '%env(LOCK_DSN)%'`). The default store, `flock`, keeps runs apart on one
host only: with several hosts give it a shared store (`postgresql+advisory://…`, Redis). Without a lock factory the
commands warn and run unguarded. A crashed run holds an expiring lock (Redis, a database table) for at most
`lock_ttl` seconds; `flock` and PostgreSQL advisory locks go with the process.

Every run records its outcome in the cache. `keycloak:events:status` says when the job last succeeded and exits 1
when that is older than `--max-age` (default `30m`), so a monitor or a health check can call it:

```bash
bin/console keycloak:events:status                              # the catch-up
bin/console keycloak:events:status --job=reconcile --max-age=2d
```

```text
catch-up, realm demo: last success 2026-12-30T12:00:00+00:00 (dispatched 3, duplicates 1, pages 1).
OK: a run succeeded within 30m.
```

A failed run is listed under its success (`Last failure …: <class>: <message>`). The status reads only the cache,
so it answers while Keycloak is down.

## Options

| Option | Default | Meaning |
|---|---|---|
| `enabled` | `false` | Turns events on. |
| `path` | `/keycloak/events` | Path of the webhook route. |
| `secrets` | `[]` | Webhook secrets; during a rotation the new and the previous one. Empty: no route. |
| `tolerance` | `300` | Seconds a signature stays valid (1–3600). |
| `dedupe_pool` | `cache_pool` | Cache pool for handled event ids. Shared by all web and worker processes. |
| `dedupe_ttl` | `345600` | Seconds an id is remembered (min. 60). |
| `messenger_bus` | `null` | Dispatch to this bus instead of the event dispatcher. |
| `lock_factory` | `lock.factory` if set | `LockFactory` service for the catch-up and reconcile runs. |
| `lock_ttl` | `900` | Seconds a run holds its lock at most. |
| `status_store` | `null` | Your `JobStatusStoreInterface` service for the last runs. |
| `status_pool` | `catch_up.cursor_pool` | Without `status_store`: the pool for the last runs. |
| `catch_up.enabled` | `false` | Registers `keycloak:events:catch-up`. |
| `catch_up.realm` | `client_realm` | Realm to read. |
| `catch_up.client_id`, `client_secret` | — | The reader client; required when enabled. |
| `catch_up.overlap_ms` | `60000` | How far back each read looks again, for events stored late. |
| `catch_up.cursor_store` | `null` | Your `CatchUpCursorStoreInterface` service. |
| `catch_up.cursor_pool` | `cache_pool` | Without `cursor_store`: the pool for the cursor. |
| `reconcile.realm` | `client_realm` | Realm to walk. |
| `reconcile.local_user_iterator` | `null` | Your `LocalUserIteratorInterface` service. |
