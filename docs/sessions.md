# Etherpad Sessions

SPDX-License-Identifier: AGPL-3.0-or-later

An Etherpad session grants access to one group until `validUntil`. Anyone
holding its id can use it. App-created protected pads each have their own
group; legacy Ownpad pads may share one.

Sessions last six hours for authenticated users and three hours for public
links. Etherpad does not track Nextcloud login state, so the app handles
session revocation separately.

**Revocation** ends live access. **Collection** removes expired sessions from
Etherpad's indexes.

How to set up the cookie that carries a session - its domain, `SameSite`,
`HttpOnly` - is in [etherpad-integration.md](etherpad-integration.md). What
happens to the pad itself when its file goes is in
[deleting-pads.md](deleting-pads.md). What all this costs is in
[architecture.md](architecture.md), "Cost at scale".

## When access ends

| What happens | Whose sessions end | When |
|---|---|---|
| A logout | Every session of that user, in other browsers too, issued by then. | In the request; the rest by a background job. |
| An account deleted | Its own, like a logout, and those of everyone its pads were shared with. | Its own in the request, as the delete starts; what is left of them and the others by background jobs. |
| An account disabled in Nextcloud | Its own, like a logout. | In the request; the rest by a background job. |
| A file moved to the trash, or deleted past it | Every session of the pad's group, whoever it was issued to. | In the request; the rest by a background job, usually within minutes. |
| A folder with more than 100 protected pads deleted | As above, for every pad in it. | The first 100 pads found in the request; the others by a background job, usually within minutes under a system cron. |
| A file seen deleted for good, whatever `delete_pad_with_file` says | As above. | By a background job, usually within minutes; thousands of pads going at once take longer. |
| A share revoked, a permission downgraded, the shares of a disabled account where Nextcloud hides them, an account blocked only in LDAP or at a SAML provider, a public link deleted | None. | At `validUntil`. |

A revoked session stops working at once: Etherpad refuses the holder's next
change. A restore gives back nothing already revoked: the next open makes a
new session. A group keeps its sessions while a bound file is in Files, or
while it holds a pad without a binding ("Revoking").

Sessions are left to expire, within six hours unless the pad goes first, when:

- a job could not be queued;
- a run gives up, or the account's job ends early ("The account's job");
- the request of a logout, a delete or a disable leaves a session valid past
  its cutoff, which no job takes ("Known gaps");
- a file's removal is not seen: moved to a trash under new ids, on a storage
  with a wrapped cache, or reported under the wrong ids (see "Deleted for
  good" in [deleting-pads.md](deleting-pads.md)).

## Opening a protected pad

`lib/Service/PadSessionService.php`:

1. Extract the group id from the pad id.
2. Resolve the Etherpad author for the Nextcloud user.
3. Create a session for that group (`createSession`).
4. Set the `sessionID` cookie.
5. Open the regular pad URL.

Every open makes a new session, except on a public link ("Public links").
Etherpad re-checks `validUntil` on every socket message and keeps the session
id it was handed when the pad connected, so a session that expires mid-edit
rejects the next keystroke, and no later cookie reaches that socket. Read in
2.7.3, 3.0.0 and 3.3.3.

### Why the cookie carries more than one session

Keeping only the newest id in the cookie would remove the browser's
credentials for other groups, even while those sessions remained valid: a
second protected pad in a second tab would cost the first tab its access, and
Etherpad would answer 403 for it.

Etherpad accepts a comma-separated list and selects a session for the
requested group. The app therefore preserves eligible ids from the incoming
cookie:

- The ids the browser sent are the candidates. Nothing is added that was not
  already there, so an open never re-issues access to a pad the user has since
  lost.
- `listSessionsOfAuthor` says which of those belong to this Etherpad author,
  which group each is for, and how long it lasts. That keeps one entry per
  group rather than one per open.
- Ids the listing does not know are dropped, and the cookie expires with the
  longest-lived id it keeps, up to 25 of them.

If `listSessionsOfAuthor` is unavailable, the open still happens but carries
only the one fresh id, and logs a warning.

### What the cookie leaves out

An id the current author does not own cannot be attributed. That covers two
cases, and only one of them is harmless:

- A protected public share opens as an Etherpad author of its own ("Public
  links"), so its session looks foreign to a logged-in user's author. A share
  and an authenticated protected pad therefore cannot be open at the same
  time.
- The session of whoever used the browser before looks exactly the same, and
  carrying it would let the next person to log in keep their pad until it
  expired.

Since nothing here can tell those apart, both are dropped.

On a public share the listing is not asked for at all. There the author is a
link's visitor, or the link itself, and Etherpad deletes no sessions; a link
opened in a loop would make every open download its pile.

### What this accepts

**One exposure yields every open pad.** Where the cookie names the shared
parent domain, script on any host under it gets every protected pad the user
has open. Before Etherpad 3.0.0 the cookie cannot be `HttpOnly`. That domain
is how the open request can read the cookie at all, and how it reaches
Etherpad, so it cannot be narrowed.

### The author

The app keeps the Etherpad author id in Nextcloud's user config, per user
(`etherpad_author_id`, with the last synced name in
`etherpad_author_display_name`). A public link's uid (`public-share:*`) stores
neither.

On each authenticated open, it attempts to sync the current display name, even
if the cached name matches: the name may have changed directly in Etherpad, by
a user renaming themselves in the pad or another integrator. If the answer is
a different author id, the cache follows it.

If session creation reports an unknown author, the app resolves the author
mapping again and retries. Other session-creation errors fail the open.

The cached id remains available either way, so a later logout can still find
and revoke the user's sessions. No table of the app's own is involved:
sessions belong to an Etherpad author, the author is cached per uid, and
`listSessionsOfAuthor` answers the rest. If a failed open dropped the id, an
emptied cache could not be told from a user who never opened a protected pad,
and a logout after a brief outage would revoke nothing. So the id stays.

## Revoking

### A logout, and an account deleted or disabled

A logout revokes every session of that user, including ones opened in another
browser. That is deliberate: a cookie copied off the machine cannot be
narrowed down by the cookie you can see, and a shared computer is exactly the
case where the copy you can see is not the only one.

What is live is revoked within the budget below: first the sessions this
browser carries, then the others; of each, first those valid past the cutoff
(below), which no job takes, then those issued by it, the latest to expire
first. The listing arrives oldest first, and the ceiling would otherwise spend
itself before reaching the one in the cookie of the person who just logged
out, or of whoever is at a pad now. What is left over, skipped or refused, is
counted and logged; what is issued by the cutoff goes to the account's job
(below), the rest expires.

The job takes the sessions issued by the second the revoke begins, and none
later: each session of an account is issued for six hours by Nextcloud's
clock, so those valid until six hours from then at the latest
(`AuthorSessionRevoker::cutoff()`). A login in another browser after a logout,
or an account enabled again, keeps its new sessions; an open in the same
second loses its own, and so does one in the request's own seconds before it
lists, as the request does not stop at the cutoff. The next open makes
another. That holds for sessions issued by servers whose clocks agree ("Known
gaps").

A session counts as expired only five minutes after its `validUntil`, an
allowance for clock skew: Etherpad judges `validUntil` by its own clock, so a
session ours calls dead may still be honoured there, and skipping it would
leave exactly the access a logout removes.

If the pad server cannot be reached the listing fails, nothing is removed,
and the logout carries on regardless, since a logout may not fail because
Etherpad is down; the job, if one can be queued, takes what it gets to before
it gives up. On a shared machine that leaves live sessions behind until then,
and a cookie still naming them; a listener has no response, so the cookie is
never cleared either.

Deleting an account revokes its sessions the same way, as the delete starts
(`RevokeSessionsOnAccountDeleteOrDisableListener`): Nextcloud removes the
account's settings, the cached author among them, before it reports the
account gone. A delete the user backend then refuses has lost them as a logout
would, and the next open makes new ones. The groups of the protected pads on
its home also go to a job ("What a delete did not reach"), which revokes the
sessions of those they were shared with.

Disabling an account revokes its own sessions the same way, once Nextcloud
reports the change (`UserChangedEvent` for `enabled`), from the user
management or `occ user:disable`. The account's settings stay, so its author
is still found; enabling it again gives nothing back. Without the account's
cookie in the request, the latest to expire go first. Those its files are
shared with keep theirs: where Nextcloud hides the shares of a disabled account
(`hide_disabled_user_shares` of `files_sharing`), their sessions run until
they expire, as after a share revoked. An account that a backend blocks on
its own side, in LDAP or at a SAML provider, raises no event in Nextcloud
and keeps its sessions until they expire.

### The account's job

`RevokeAuthorSessionsJob` (`AuthorSessionRevoker`) is queued, due at once, when
a logout, a delete or a disable left live sessions issued by the cutoff, had
no time to list them, or could not list them. A delete or a disable queues it
a minute out as well, whatever its request left: an open whose permission
check passed before can issue its session after the listing, and has most
often done so by then. Either takes an author: an account with none, or with
one Etherpad answers it does not know, gets no job. The job runs under the
account's Etherpad author and the revoke's cutoff, so a deleted account's
sessions go too. A pass lists the author's sessions, then deletes the live ones
issued by the cutoff, the latest to expire first. A pass that deleted some is
followed by another a minute later. The job ends when a pass finds none left,
or Etherpad does not know the author; from the cutoff and the five-minute
allowance on none can be live, and it ends without asking. A pass that fails or
deletes nothing is retried after 1, 5 and 15 minutes, counted from the first
again after one that deletes some; then the job gives up, says so in the log,
and the rest expires. A listing past 16 MiB, about 150,000 sessions, ends the
job at once with a warning: reading it could take more memory than PHP has, and
no retry would read less. One just under it takes about 170 MiB to read, within
the 512 MB Nextcloud recommends; a lower `memory_limit` can stop the cron run
before the warning, and as Nextcloud has taken the job by then, nothing
retries.

Entries Etherpad lists and cannot describe go to no job: whether one is live
cannot be told. The request's listing counts them as left to expire. Where it
made none, each row of the job counts them at its first listing that succeeds:
after a delete or a disable that can be two lines, each with what its own
listing saw.

### A delete

A delete, to the trash or past it, revokes the sessions of the protected pads
it removes (`RevokeSessionsOnDeleteListener`): the trash keeps the pad, and a
session would keep giving access to it. Nothing here stops the delete.

The pads are found before the delete (`BeforeNodeDeletedEvent`): a file's own
row, or every active protected row under a folder. The folder is walked down
the file cache's `parent` index one level at a time, whatever the files are
called (`ProtectedPadsOfNode`). There is no walk at all when the instance has
no active protected pad. The walk runs in the delete's request and stops past
100 pads or at 10,000 folders, with an `info` line.

The sessions are revoked once the delete is done (`NodeDeletedEvent`). If the
delete fails, for example on a file locked by a sync, no session goes. For
each group, `PadSessionRevoker::revokeForPads()`:

- lists its sessions; a group with no live session asks nothing more;
- revokes them only if the group holds no other pads
  (`ManagedPadLifecycle::groupHoldsOnly()`, with all the pads leaving together
  counted as none): a legacy `.pad` may name someone else's group (see
  "Removing a pad" in [etherpad-integration.md](etherpad-integration.md));
- goes on to the next group only after that, so a slow Etherpad spends the
  budget on deletes rather than on listing every group.

Sessions that expire last go first: they most often belong to whoever is at
the pad now.

### The group's job

After that, every group the delete touched, except one gone already, goes to a
background job (`RevokeGroupSessionsJob`, `GroupSessionRevoker`), whose
argument is the group's id alone. It revokes what the request left: what went
past the budget, what was refused or failed, every group not asked, and a
session an open under way makes after the listing. A group holding other pads
too is the job's to judge.

**A group loses its sessions only when every pad has a binding and every bound
file is outside Files**, either in a trash or absent from the file cache
(`BindingService::anyInFiles()`).

What the job has not revoked by the time a bound file is back in Files stays,
and whoever opens the file gets a session of their own; what was revoked
already is not given back. A pad without a binding also prevents revocation: a
legacy Ownpad group may contain pads the app does not own.

In Files means reachable under a user's `files/`: a trash does not count, nor
a share's mount, whose row outlives the file's move.
`BindingService::anyInFiles()` has the details.

The first pass is scheduled one minute after the delete. After a pass finds no
remaining live sessions, the job checks once more ten minutes later for
sessions created by an open already in progress, and no third time. It stops
without that second check if the group is gone, a bound file is restored to
Files, or a pad has no binding.

Before each session deletion, the job rechecks file locations. Mounts are
checked before the first deletion and whenever a file moves. These checks
protect sessions issued after a restore or through a newly added mount, such
as a team folder joined. File and mount lookups run in batches of 500.

The passes are paced as the collector's are (`SessionSweepJob`): back a minute
later while there is more. A failed pass is retried after one, five and
fifteen minutes; after the third the job stops with a warning, and what is
left expires on its own.

### What a delete did not reach

If the request's walk is incomplete, `RevokeFolderSessionsJob` scans active
protected bindings for files still under the trashed folder and queues their
group jobs. The scan stops if the folder is restored or disappears from the
file cache. Its queries' limits bound what they return, not what the database
reads.

`GoneFilesListener` handles permanent removals, including files purged from a
trash, a folder deleted past the trash, and files belonging to a deleted
account. It queues `RevokeGoneFilesSessionsJob` in batches of up to 100
protected groups, and that job queues each group's own.

### Budgets

| Who | Deletes | Time |
|---|---|---|
| A logout, an account deleted or disabled | 25, enough for every id a cookie can hold | 2 s, each call given what is left of it |
| A pass of `RevokeAuthorSessionsJob` | 250, from one listing of at most 16 MiB and 15 s | 20 s |
| A delete's request | 100, over all the groups it takes | 2 s |
| A pass of `RevokeGroupSessionsJob` | 250 | 20 s |
| A run of the collector | 250, from one listing of at most 4 MiB and 15 s | 20 s |

The requests, the jobs and the collector all delete through
`SessionDeletes`. A session Etherpad refuses to delete blocks no other, up to
twenty failed or refused deletions in a row and fifty in a run.

A failure that reads as Etherpad unreachable counts towards an outage: in a
request at once, in a background run only when Etherpad then does not answer
at all. Five with no successful deletion or group listing between them end the
run (`EtherpadClientException::isEtherpadUnreachable()`,
`ManagedPadLifecycle::answers()`, `RunBudget::forRequest()`).

## Known gaps

**Losing access any other way revokes nothing** (the table's last row).
Covering those one event at a time means enumerating every way access can end,
and that list has no natural end. A public link in particular opens under
authors of its own, each visitor's kept only in their session and the link's
never cached, so there is nothing to look the sessions up by. The direction
that does close them is the other one: short sessions that have to be renewed
against a live permission check.

**A session can still expire while someone is editing.** Nothing renews a
session mid-edit, as the pad talks to Etherpad directly once it is open
("Opening a protected pad"). The window is the session's lifetime: six hours
from the open, at least two for a public link.

**Reopening a pad leaves the earlier session behind.** Only the cookie forgets
the previous one, so a pad reopened often carries several live sessions for
one group. A logout has to read all of them ("Collecting expired sessions").

**An open already in flight can keep its session.** Opens that have passed
their permission check can issue sessions after the revoke has listed what to
remove. The window is short. After a delete or a disable a pass of the
account's job is due a minute later, and runs when Nextcloud's cron picks it,
which a long queue can put off. It takes a session whose open set its expiry by
the second the revoke began; an open that set it later issues one valid past
the cutoff, which stays, as a new login's does, and so does one issued after
the job's last pass. A delete revokes before Nextcloud removes the account, so
an open the account starts in between sets its expiry later too. An account's
first open keeps its session too when the revoke finds no author yet to queue
the job under. A logout queues no job for them, as logouts are frequent and
each would cost a job and a listing more. A file's delete catches them, through
its group's job ("The group's job").

**The cutoff goes by the clock of the server the revoke runs on.** With
several Nextcloud servers whose clocks are apart, a session issued just before
the revoke by one running ahead is valid past the cutoff: the request tries
it, but no job does, so left by the request, or not listed, it expires on its
own. One issued just after the revoke by one running behind is not past the
cutoff, and the job takes it from a login that came later. Either window is as
wide as the clocks are apart.

**Two Nextclouds pointed at one Etherpad share an author.** The mapper is
`nc:<uid>`, which Etherpad stores globally, so a logout, a deleted or a
disabled account on one instance can end the other's sessions of the same
uid. The mapper is asked for on every open, so changing its
shape re-issues an author for every existing user and orphans their live
sessions. Naming it per instance therefore needs a migration, and is not done
here.

## Collecting expired sessions

Etherpad never removes a session once it expires, and `listSessionsOfAuthor`
walks the author's whole index one awaited lookup at a time, expired entries
included. The cost of an open that lists them would grow with past opens
rather than with live access.

An open leaves the author's id in the job table, and a queued job does the
rest (`CollectExpiredSessionsJob`). The id says which author to look at, not
whether there is anything to collect: that answer is the listing, and the
listing is the slow call, so it belongs in the job together with the deleting.
This also reaches the case a request could not: the first open of a browsing
session carries no cookie ids and so makes no listing.

A public link's open that made a session queues a sweep of the group
(`CollectExpiredGroupSessionsJob`), which collects every author's expired
sessions through `listSessionsOfGroup`, at most hourly while some are live.
That also keeps short the listing a delete's revoke reads. A visitor's author
is collected this way only, so a link's visitors queue one sweep. The link's
own author gets a sweep of its own as well, because a group can hold more
sessions than one run can list.

**Listing limits.** A sweep's listing is read up to 4 MiB, tens of thousands
of sessions, rather than whole into a job's memory, and the account's job's up
to 16 MiB ("The account's job"); a revoke's other listings are read whole. An
author's index past the sweep's cap shrinks only through the sweeps of groups
a public link is opened for, or as a pad's group is deleted for good. A
timeout below that cap points at how fast Etherpad's database answers.

**Retries and parking.** A listing too long to read parks the sweep for a day,
with a warning that says why. One timing out while Etherpad answers otherwise
is tried again a minute later, as passing load may be all it is, and a timeout
on any retry parks it. A parked sweep lists nothing and no open queues it, and
after that day the next open does: an index in use is listed, and warned
about, once a day until it shrinks. A proxy that gives up within the app's 15
seconds answers with an HTTP error, which backs off as any other. A sweep that
gives up says so as info, not a warning: an open queues it anew.

**The next run.** A run requeues itself for the rest. A run with nothing to do
comes back when the earliest session still standing falls due, which also
keeps the next open from queueing a second sweep. An author or group Etherpad
no longer has ends the sweep. Nothing is deleted until five minutes after
expiry, for the clock skew above.

This assumes `deleteSession` removes the id from both indexes.
`tests/e2e/specs/etherpad-session-index.spec.ts` holds this by counting raw
API keys, since the client drops the entries a surviving key leaves. Where
they survive, collecting cannot shrink the index, and the sweep says so in the
log.

Not covered:

- live sessions, which keep an open pad working;
- authors nobody opens a pad for, in a group no public link is opened for;
- an author's index past the sweep's cap, when no public link is opened for
  its groups;
- a link's visitors in a group too long to list.

What they leave costs storage, and the length of the listing a revoke reads.
Recording each session's id at issue time would remove the listing; renewing
sessions instead of minting them would remove the pile.

## Public links

### Each visitor's author

Etherpad takes the author of a session over the browser's own, so a writable
link to a protected pad that opened as one author would show all its visitors
as one: one colour, and one name, which any of them could change for all. Each
visitor opens as an author of their own, `nc:public-share:<link>:<visitor>`
(`PublicLinkVisitors`):

- `<link>` is the first 32 hex characters of an HMAC of the share token under
  the instance's secret. Etherpad keeps the author mapping beyond the session,
  and the token itself would give the share link to anyone who can read that
  mapping.
- The visitor's id is random and kept in Nextcloud's session of the public
  page, for this link: the same author on every open while that session lives,
  a new one in a new browser session. No cookie of its own. The session keeps
  the Etherpad author too, so an open does not ask Etherpad for it; one
  Etherpad no longer has is asked for anew.
- The app gives a visitor no name. Etherpad lets them set one, which stays on
  their author; a name given on every open would overwrite it.
- A request without the session cookie is a new visitor, and each visitor
  makes an author Etherpad never deletes. So a link has at most 250 visitors
  of their own an hour, and a visitor is counted in every hour they open it.
  Any past the count open as the link itself, `nc:public-share:<link>`, named
  "Public share", one author for all of them. Writing works the same, only the
  colours are shared, and the log says so once an hour for the link.
- Counting takes a memory cache. With only a local one (APCu), the count holds
  for each web server on its own; without one, or while it fails, a visitor
  not yet counted this hour opens as the link. The keys carry an HMAC of the
  token, not the token.
- What the count bounds: a loop of requests without the session cookie makes
  up to 250 authors an hour for a link, 6,000 a day while it runs, and
  Etherpad deletes none. The public open's throttle, 300 calls a minute for an
  address, does not bound it lower.
- In a frame on another site, the browser does not send Nextcloud's session
  cookie, so every open there is a new visitor, until the hour's count, then
  the link. Writing works the same; it costs authors and colours.

### Sessions handed out again

Public links reuse sessions, since Etherpad keeps every session: a session per
open could outrun collection and grow a group's listing past what a revoke can
read in time. `PublicLinkSessions` caches a session for the same author and
group for up to one hour:

- With a distributed memory cache, a visitor makes about one new session an
  hour for each pad, however often they open it. Opens that miss the cache at
  the same moment make one each. A local cache holds for each web server on
  its own, as for the count above. Without any, every open makes a session,
  and only the throttle on the public open bounds them. A cache that fails
  keeps nothing and fails no open, and the log says so, since each open then
  makes a session again.
- The cache only points; Etherpad decides. A kept session is handed out only
  once Etherpad confirms that it exists, that it belongs to the opener's
  author for the pad's group, and that it runs at least as long as a new one
  would, less the time it is kept. A session revoked with the file's trash
  does not pass. A session is kept for an hour. It lasts three, so a visitor
  can write for at least two.
- If Etherpad's answer about a kept session cannot be read, the app logs it
  and makes a new one per open. A check that times out fails the open, as
  making one would only wait out another.
- The key is an HMAC of the Etherpad address, the uid opened as and the group
  under the instance's secret, so it does not give away the token. The value
  is the session id, the credential the cookie carries, in the server's own
  cache.
