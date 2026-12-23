# stijnhau/moderation-bundle

User moderation for Symfony apps, shared by CityWars, Crime-Life and F1Manager:
temporary or permanent bans and mutes with a reason, granting and revoking admin,
reports by users, automatic abuse flags, one audit log of who did what, and ban enforcement at login and in open sessions.

| Piece | What it does |
| --- | --- |
| `Model\ModerationTrait` + `ModeratableUserInterface` | Ban/mute state on the app's user entity: banned at/until/reason, muted at/until/reason. A ban with no end is permanent. |
| `Service\Moderation` | `ban()`, `unban()`, `mute()`, `unmute()`, `grantAdmin()`, `revokeAdmin()`, each with its rules and saved together with its audit log entry. `assertNotMuted()` is for the app's forum, message and chat guards. |
| `Model\AbstractAuditLogEntry`, `Service\AuditLog`, `Query\AuditLogReader` | The audit log: action (your own names), actor (null for the system), subject user plus a frozen description, JSON details, and time. Moderation records its own actions; record anything else with `AuditLog::record()`. |
| `Model\AbstractReport`, `Service\Reports`, `Repository\AbstractReportRepository` | Users reporting each other, or something someone wrote: `submit()`, `close()` and the admins' queue. See [Reports](#reports). |
| `Model\AbstractAbuseFlag`, `Service\AbuseFlags`, `Repository\AbstractAbuseFlagRepository` | Flags users worth a look, such as someone several people reported this week. See [Abuse flags](#abuse-flags). |
| `Security\BannedUserChecker` | Refuses banned users at login (as the firewall's `user_checker`, or called from yours). |
| `Security\ActiveBanListener` | Logs a banned user out on their next request, adds a flash, and redirects to login. `BannedUserLoggedOutEvent` lets you adjust the response. |

The admin screens are the app's own.

## Install

```sh
composer require stijnhau/moderation-bundle
```

1. The user entity implements `ModeratableUserInterface` and `use ModerationTrait;`
   (you add `getModerationName()`, `isAdmin()`, `grantAdmin()`, `revokeAdmin()`).
2. Map an audit log entry: `#[ORM\Entity] class AuditLogEntry extends AbstractAuditLogEntry {}`.
3. Configure `config/packages/stijnhau_moderation.yaml`:

   ```yaml
   stijnhau_moderation:
       user_class: App\Entity\User
       require_reason: true
       protect_admins: true             # admins can't ban or mute other admins
       audit_log:
           entry_class: App\Entity\AuditLogEntry   # ~: no audit log
           per_page: 50
       actions:                         # your audit log's names for these actions
           banned: user.banned
           unbanned: user.unbanned
           muted: user.muted
           unmuted: user.unmuted
           admin_granted: admin.granted
           admin_revoked: admin.revoked
       reports:
           details_min: 0               # characters; 0: details are optional
           details_max: 1000            # also for the admin's note
           one_open_per_user: false     # true: no second report while the first is open
           limiter: ~                   # a framework.rate_limiter name: reports per reporter
       abuse_flags:
           flag_class: App\Entity\AbuseFlag   # ~: no abuse flags
           repeated_reports:
               enabled: true
               min_reports: 3           # still open,
               min_reporters: 2         # from this many different people,
               days: 7                  # in this many days
           linked_accounts:
               min_accounts: 3
       enforcement:
           enabled: true
           redirect_route: app_login
           priority: -10                # kernel.request, after the firewall
           message_permanent: stijnhau_moderation.banned_permanent   # `security` domain, %reason%
           message_temporary: stijnhau_moderation.banned_until       # also %until%
   ```

4. `security.yaml`: `user_checker: Stijnhau\ModerationBundle\Security\BannedUserChecker`,
   or call it from your own checker.
5. `bin/console make:migration`.

## Reports

Optional: without a report entity nothing is added to the database. Map one, with
any extra columns or relations, and a repository:

```php
#[ORM\Entity(repositoryClass: ReportRepository::class)]
class Report extends AbstractReport
{
    public function getReason(): ReportReason   // your enum, stored as its value
    {
        return ReportReason::from($this->reason);
    }
}

/** @extends AbstractReportRepository<Report> */
class ReportRepository extends AbstractReportRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Report::class);
    }
}
```

```php
$reports->submit(new Report($reporter, $author, ReportReason::Spam, $details, $clock->now(), $post->getBody(), $postUrl));
$reports->close($report, $admin, AbstractReport::DISMISSED, 'Just banter.');
```

`submit()` refuses reporting yourself and applies the `reports` rules; checking
that the reporter can see what they report is up to you. `close()` refuses a
report that is already closed. The resolution can be any string or enum of
yours. Pass `flush: false` to save your own change, such as deleting the
content, together with the decision.

The repository has `queryNewestFirst()`, `queryOpenFirst()`, `countOpen()`,
`findAgainst()`, `findByReporter()` and `countOpenAgainst()` (open reports and
different reporters since a date, to spot a pattern).

Deleting a user's row deletes the reports by and about them. The reported user
shouldn't learn who reported them: mind that in data exports.

## Abuse flags

Optional too: set `abuse_flags.flag_class` to an entity extending
`AbstractAbuseFlag`, with a repository extending `AbstractAbuseFlagRepository`
(both work like the report ones above; keep the flag's constructor). A flag only
tells the admins to take a look: it never bans or mutes anyone. A user has at
most one open flag.

- **Repeated reports**: checked by `Reports::submit()`. Nothing to call, unless
  you pass `flush: false`; then call `AbuseFlags::checkReports($report)` after
  your own flush.
- **Linked accounts**: `AbuseFlags::checkLinkedAccounts($users)` flags them all if
  there are at least `min_accounts`. You decide what links them, such as the
  address they registered from.
- **Your own pattern**: `AbuseFlags::raise($user, 'some_reason', ['amount' => 5])`,
  with a text for `abuse_flag.some_reason` in the `stijnhau_moderation` domain
  (`%amount%`).

`AbuseFlags::dismiss($flag, $admin)` closes one. A flag stores facts rather than a
text, so `{{ flag|trans }}` explains it in the admin's own language. The
repository has `queryOpenFirst()`, `findOpen()`, `countOpen()` and `findOpenFor()`.

Time comes from the `clock` service. Errors are `ModerationException`s, with keys
in the `stijnhau_moderation` domain (en/nl/fr included).

## License

MIT, see [LICENSE](LICENSE).
