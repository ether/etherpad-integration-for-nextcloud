# Pad Templates

Users can pre-fill new `.pad` files with content from a template they prepared once. The plugin hooks into Nextcloud's existing template flow, so templates appear in the picker NC already shows for **+ → New pad**.

## Where templates come from

Two sources feed the same picker.

### Personal templates

Every `.pad` in a user's own *Templates* folder is offered to that user, and to nobody else. With Nextcloud's defaults an account gets the folder at its first login, as `/Templates` or under that name in the account's language. An instance that sets `skeletondirectory` or `templatedirectory` in `config.php` can leave accounts without one.

A user without one creates it in Files with **+ → Create templates folder**; a folder that is merely named *Templates* is not one. Nextcloud shows the entry only while the account has none. Files has no setting for choosing another folder; the one in Nextcloud Office's settings is for office documents, not for pads.

### Admin templates (instance-wide)

An admin can upload `.pad` templates under **Administration settings → Pads**. They are offered to every account the app is enabled for, with no per-user setup — this is the one source a user cannot opt out of or misconfigure. It is also the one for a team's templates, though every account then sees them: sharing a personal *Templates* folder hands over its files, but does not by itself put them in anyone else's picker.

They are stored in the instance's `appdata` directory, not in anyone's files — in `templates`, next to the `type_templates` folder holding the marker files behind the tiles. The two are kept apart so an uploaded template can never be mistaken for a tile. Practical consequences:

- A full backup of the data directory covers them; a per-user export does not.
- There is no versioning and no trash behind that folder. Uploading over an existing name is refused unless the request says it means to replace, and the admin page asks first — the previous file is gone for good.
- They are not visible in the Files app and are not searchable; the settings page is the only place they are listed.

A pad type tile sits next to them in the picker: **Public pad** appears when both pad types are enabled, so a user can pick the type without changing any setting. It carries no content. The blank entry creates a protected pad, which is why there is no tile for that type — but only while protected pads are enabled: with that type switched off, the blank entry creates a public pad instead, and the tile is not offered because there is nothing left to choose between. The access rights differ, so it is worth being precise about it. A second tile, **Public pad from URL**, links a pad on another Etherpad server; it appears while `allow_external_pads` is on, independently of the pad types, because an external pad is not one. Both labels are the marker files' own names and therefore untranslated — see [i18n.md](i18n.md).

The external tile carries a *template field*, so Nextcloud's own picker asks for the pad's address and hands the answer to the create listener: the file is linked as it is created, once the remote pad is fetched. An address that is missing or cannot be reached removes the file again - unless it was written meanwhile, or cannot be checked - and Nextcloud reports a create failure — better than leaving a `.pad` behind that would become an ordinary local pad on first open.

If the remote server refuses to export the pad's text, the file is still linked and opens, but its stored snapshot stays empty. The picker has no place to say so; the viewer notes it when the pad is opened, and the server log carries the reason.

Note for other integrations: Nextcloud dispatches `BeforeGetTemplatesEvent` before answering which fields a template has, and Collabora's listener answers for *every* template in that event, overwriting the fields of each. A provider that sets fields only in `getCustomTemplates()` therefore loses them on an instance with Collabora installed. This app sets them again from its own listener, registered below the default priority so it runs after Collabora's – and after any other listener that kept the default.

## Creating a template

1. Create or copy a `.pad` file into your *Templates* folder (see [Personal templates](#personal-templates)).
2. Edit the pad and write the boilerplate you want every new copy to start with.

## Using a template

When the user clicks **+ → New pad** in the Files app, Nextcloud's template picker lists every `.pad` in their *Templates* folder together with the admin templates and the pad type tiles. Selecting a template creates a new pad in the current folder with:

- a freshly provisioned Etherpad pad on the server,
- the template body copied across (placeholders resolved — see below),
- a new binding row so the pad and the `.pad` file stay linked.

If the user picks "Blank" instead of a template, Nextcloud makes an empty file and the app writes its frontmatter right away; should that fail, the file's first open does. The pad type is then the default one, protected, unless the admin switched protected pads off; in that case a blank pad is created as a public pad, readable by anyone with the link.

In a folder shared from another Nextcloud the picker leaves the file empty, except for the external tile: a template's copy, the user's or an admin's, is emptied; a copy changed since, or one whose emptying fails, fails the create.

Until the Etherpad base URL is saved, **+ → New pad** offers no pad of this Nextcloud's Etherpad: neither the type tile nor the admin templates, and without `allow_external_pads` no entry at all. With it on, the entry stays for the external tile, which needs no Etherpad here. The admin form saves the base URL only with the API key. The picker can still lead to a create: from "Blank", the user's own template, or a tile from before the settings changed. With no key, or with neither the base URL nor an API URL of its own saved, such a create removes its file again, unless it was written meanwhile, and Nextcloud reports a create failure.

With both pad types switched off, **+ → New pad** likewise stays only while `allow_external_pads` is on, for the **Public pad from URL** tile. Nextcloud's picker still shows "Blank" and the user's own templates, and a create from either fails the same way.

Where an admin has limited the app to groups, only their members see **+ → New pad**. Nextcloud asks the app's template hooks for every user, and its template endpoint can be called without the entry, so the hooks check that the app is enabled for the user (`AppAccess`). For anyone else, a tile or an admin template is refused before Nextcloud creates the file. A create from the blank entry or from the user's own template provisions no pad. The file Nextcloud already created stays as it was given, empty or a copy of the template: removing it again could not be told apart from a file written meanwhile, which a delete that skips the trash would take for good.

The same users get no pad viewer in Files or the Viewer either: its calls would go to the app's routes, which Nextcloud refuses them, so a `.pad` file shared with them gets Nextcloud's own handling. A public link to a pad still opens for anyone, signed in or not.

## Placeholder syntax

Placeholders in the **body** are resolved when the new pad is created. The template's filename is **not** rewritten — see the next section. Syntax: `{{<resolver>[:<arg>][|<format>]}}`.

| Token | Result | Example |
|---|---|---|
| `{{date}}` | today, ISO `Y-m-d` | `2026-05-17` |
| `{{date\|d.m.Y}}` | today, custom PHP date format | `17.05.2026` |
| `{{date:next monday}}` | relative date via `strtotime`, ISO | `2026-05-18` |
| `{{date:next monday\|d.m.Y}}` | relative date with custom format | `18.05.2026` |
| `{{date:+7 days}}` | 7 days from today | `2026-05-24` |
| `{{user}}` | current user's display name | `Erika Mustermann` |
| `{{user.uid}}` | current user's UID | `emustermann` |

Unknown directives (`{{forecast}}`), placeholders that hold another `{` and date expressions PHP cannot read stay as written; a valid placeholder inside another one is still filled in. The new pad is made from the template's HTML. There, a placeholder that is only partly formatted, with the month in bold, say, stays as written too: format a placeholder as a whole or not at all.

## Filename templates (not supported)

Placeholders in the template's filename are **not** rewritten. Nextcloud's `+ New pad` flow asks the user for a filename **before** showing the template picker, and `TemplateManager::createFromTemplate` re-fetches the new file by that user-typed path *after* our event fires. Renaming during the event causes NC's lookup to throw `NotFoundException` and the create call returns 403 to the client.

The new file ends up at the name the user types into NC's filename dialog. Body placeholders still get resolved.

## API for custom frontends

Custom frontends that don't go through Nextcloud's native `+ New pad` menu can call our own endpoint instead, which bypasses NC's `TemplateManager` entirely:

```
POST /index.php/apps/etherpad_nextcloud/api/v1/pads/from-template
Content-Type: application/x-www-form-urlencoded
requesttoken: <csrf>

file=/Meetings/Protokoll {{date:next monday|d.m.Y}}.pad&templateFileId=1234
```

Differences from the NC-native flow:

- **Filename placeholders are applied.** Pass `{{date}}` / `{{user}}` tokens in `file` and the endpoint resolves them on the server side before creating the file. A user value fills one segment: separators, control characters and what the admin forbids in a name become a space, a display name loses its leading spaces and dots, and one that leaves nothing gives way to the UID; a UID that leaves nothing refuses the create. The NC web flow can't do this because of how `TemplateManager` re-fetches by the user-typed path.
- **Any `.pad` in the user's userspace works as a template.** Pass any `templateFileId` the user has read access to; the source doesn't have to live in the *Templates* folder. Caller-side filtering (current folder, ancestor scan, explicit team list) is up to the frontend.
- **Single atomic call.** The endpoint provisions the pad, writes the file, creates the binding, and returns `file_id` + `pad_id` + `viewer_url` in one response.

Response shape on success (200):

```json
{
  "file": "/Meetings/Protokoll 18.05.2026.pad",
  "file_id": 4321,
  "pad_id": "p-newpad",
  "access_mode": "protected",
  "pad_url": "https://pad.example.test/p/p-newpad",
  "viewer_url": "/index.php/apps/files/files/4321?dir=%2FMeetings&editing=false&openfile=true"
}
```

The error responses are listed with the endpoint, `POST /api/v1/pads/from-template`, in [api-reference.md](api-reference.md).

## Caveats

- **External pads (`ext.*`)** can't be used as templates — they hold only a snapshot, not Etherpad-side content. The new file is reset to empty and the user gets a clean blank pad instead, as under the next point.
- **Failed template materialisation falls back to a blank pad**, unless this instance can make no pad at all (see [Using a template](#using-a-template)). If materialising throws (binding race, Etherpad unreachable, malformed template), the byte-copy NC made is emptied while the file still holds it, and made a blank pad right away; should that init fail as well, the first open initialises the file. A file written meanwhile is left as it is.
- **Placeholder substitution applies to both the plain-text and the HTML snapshot in the body**. If a placeholder ends up inside an HTML attribute (`<a href="{{date}}">`), it gets resolved too — keep placeholders in human-readable locations to avoid surprises.
- **No "is a template" flag** — every `.pad` in the user's *Templates* folder is a candidate, and every `.pad` an admin uploaded is offered to every account the app is enabled for. Nothing inside the file marks it as a template.
- **A template keeps its own access mode**, unless the admin switched that pad type off. In that case the pad is created in the enabled mode instead of failing, so the template's content still lands. With no pad type enabled at all, template creation is refused. Be aware this can widen access: a protected template creates a public pad when protected pads are off — on such an instance that is the only option, but the resulting pad is open to anyone with the link.
