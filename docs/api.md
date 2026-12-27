# API

Cosray's JSON API serves headless frontends and integrations: a frontend reads published content, and an integration reads and writes every state. Clients send a token, unless a site lets anyone read what is public. Both use the same endpoints; [node permissions](application.md#node-permissions) decide what a client sees. The implementation lives in [Api/](../src/Api/).

## Enabling it

The API is off until a site mounts it:

```php
$app = App::create($root, [
    'api.path' => '/api',
    'api.origins' => ['https://www.example.com'],
    'api.max_age' => 60,
]);
```

By default every request needs a token, and one without answers `401`. `'api.anonymous' => true` lets anyone read published nodes of routable types, the menus and single assets: what the website shows, but listable as a whole, with a type's `#[Permission]` deciding which nodes are left out. [Previews](#previews) and [page URLs](#routing) work either way.

`api.origins` lists the origins whose browser scripts may call the API; `'*'` allows any. With listed origins every response varies on `Origin`, so a shared cache does not hand one origin's answer to another. The API reads no cookies, so it never allows credentials. `api.max_age` lets shared caches keep anonymous reads for that many seconds; without it they revalidate. Responses to requests with a token are never cached.

Node paths at or below `api.path` are refused when saved, like the panel's. `app.url_prefix` applies as for every route: with `/site`, the API answers below `/site/api`.

## Requests and responses

Clients authenticate with an [API token](application.md#api-tokens) in `Authorization: Bearer <token>`; the API reads no cookies. A request without the header is anonymous and refused unless [`api.anonymous`](#enabling-it) is set. A header that is not a bearer token, or a token that is unknown, revoked or expired, answers `401` instead of falling back to anonymous access.

Without a token, where that is allowed, a client reads published nodes of routable types. With a token, it reads what its user's roles allow. A node the client may not read answers `404`, as if it did not exist.

Responses are JSON. Errors are [problem details](https://www.rfc-editor.org/rfc/rfc9457) with `Content-Type: application/problem+json`, `status`, `title` and usually a `detail`; invalid content adds `errors`. `400` means a malformed request, `401` a missing token or one that does not authenticate, `403` a write the token may not make, `404` an unknown endpoint or a node the client may not read, `409` a conflict such as a duplicate uid or handle, `412` a failed `If-Match`, `415` a body that is not JSON, `422` invalid content, and `503` an unreachable database, with `Retry-After`. A site's own `error.renderer` does not change them.

`?locale=` selects the locale values resolve in, through its fallbacks; it defaults to the default locale, and an unknown locale answers `400`.

`?locales=it,nl` names the locales a request reads and writes instead, for an application whose users each work in some of the site's locales. Their order replaces the configured fallbacks: values resolve in the first, Italian, then in Dutch and in no other, so `locales=it` reads Italian alone. The other locales are neither shown nor changed:

- `title`, `path` and the resolved view follow the order, as do filters and sorting; the search runs in the first. `paths`, `view=locales` and `view=source` leave the other locales out.
- A [write](#writing-nodes) sets the named locales alone, and a required value is needed in the first of them instead of the default locale.

Send one of the two parameters: both together, an unknown locale or one named twice answer `400`. Ordering by title along such a list uses no index. The paths a type's route generates still cover every configured locale, so a route that takes a translated field needs a value each of them resolves.

## Endpoints

| Endpoint | Answers with |
| --- | --- |
| `GET /api` | `defaultLocale`, `locales` with their fallbacks, the `types` the client reads, and the `user` its token acts as |
| `GET /api/types` | The readable types, each with `route`, allowed `children`, and the `actions` the client may take |
| `GET /api/types/{type}` | One type with its field schema and defaults |
| `GET /api/nodes` | A list of nodes; see [listing nodes](#listing-nodes) |
| `POST /api/nodes/query` | The same list, with the parameters in a JSON body |
| `GET /api/nodes/{uid}` | One node; takes `view`, `fields` and `deleted` |
| `POST /api/nodes` | Creates a node; see [writing nodes](#writing-nodes) |
| `PUT /api/nodes/{uid}` | Creates the node under this uid or replaces its content |
| `PATCH /api/nodes/{uid}` | Applies a JSON Merge Patch |
| `DELETE /api/nodes/{uid}` | Soft-deletes the node; `?children=true` takes its descendants along |
| `GET /api/search` | Full-text search; see [search](#search) |
| `GET /api/route` | The node at a URL path, or where it moved; see [routing](#routing) |
| `GET /api/menus`, `GET /api/menus/{handle}` | Menu handles, and one menu's items as the website shows them |
| `GET /api/assets`, `GET /api/assets/{uid}`, `POST /api/assets` | The asset catalog; see [assets](#assets) |

The field schema lists every field with its `name`, its `type` (the field class as a name: `RichText` reads `rich-text`), `label`, `description`, `required`, `translate` and `translateMode`, and the `options`, `limit`, `syntaxes` or `columns` it declares. Blocks and entries fields add their `rows` with each row type's fields. `default` is the value a new node starts with, in the [source view](#nodes).

## Nodes

A node carries `uid`, `type` (the type handle), `handle`, `parent` (a uid), `locale`, `title`, `path` (in the locale or its fallbacks), `paths` by locale, `published`, `hidden`, and `created`, `changed` and `deleted` as UTC RFC 3339 times. Paths leave out `app.url_prefix`. No user data appears. A [record](content.md#publication) has no publication and carries neither `published` nor `hidden`.

The resolved view, the default, adds `fields`: every value resolved for the locale, ready to render. `view=locales` adds `fields` with every translated field as a map by locale; see [values by locale](#values-by-locale). `view=source` adds `content` instead: the stored values of every locale, without the field class, in the shape writes accept. `fields=title,teaser` limits any view to the named fields; names a node lacks are skipped.

```json
{
	"uid": "k3x9aaqwt7mnb",
	"type": "article",
	"handle": null,
	"parent": null,
	"locale": "en",
	"title": "Our offer",
	"path": "/offer",
	"paths": { "en": "/offer", "de": "/angebot" },
	"published": true,
	"hidden": false,
	"created": "2026-10-01T08:00:00Z",
	"changed": "2026-10-20T14:12:09Z",
	"deleted": null,
	"fields": {
		"title": "Our offer",
		"intro": { "html": "<p>What we do.</p>" }
	}
}
```

### Resolved values

`Value::json()` gives each field's resolved value, so custom fields define theirs in their value class.

| Field | Value |
| --- | --- |
| Text, Textarea, Iframe | A string, empty when unset |
| RichText, RichLine | `{html}`, rendered with internal links resolved, or null when empty; a line without `<p>` |
| Code | `{code, syntax}`, or null when empty |
| Number | A number or null |
| Decimal | An exact decimal string such as `"123.4500"` or null. Send decimals as strings on writes too: a fractional JSON number is rejected. See [numeric fields](controls.md#numeric-fields). |
| Checkbox | A boolean, or null for a nullable checkbox without a value |
| Option, Radio, Color | A string or null; colours as `#rrggbb` |
| Date, Time, DateTime | `YYYY-MM-DD`, `HH:MM`, or UTC RFC 3339; null when unset |
| Youtube | `{id, ratio}`, like `16/9`, or null |
| File, Video | `{uid, url, filename, mime, bytes, title, caption}`, or null; `caption` is `{html}` or null |
| Image | The file members plus `alt`, `attribution`, `link` as `{href, target?, rel?}` or null, `width`, `height`, `focal`, and `sizes`, a URL for every [named size](media.md#urls-and-image-sizes). A [crop](media.md#focal-point-and-crop) applies to the URLs and dimensions, and `focal` is relative to the cropped image |
| Files, Images | A list of those objects |
| Reference | A list of `{uid}` |
| Link | `{href, target?, rel?}`, like an image's link, or null without a target or when it is gone |
| Entries | A list of `{uid, type, fields}`, `type` naming the row type by handle |
| Blocks | `{columns, blocks}`; each block has `uid`, `type` by handle, `layout`, `fields` and `meta`, its settings such as `class` resolved like values; a split has `blocks` instead of `fields`, and its `type` is null |

File URLs are absolute, also in the HTML of rich text and in links to files: they start with the scheme and host of the request, or those of `app.url` where there is no request, and include `app.url_prefix`. Links to pages stay root-relative, so a frontend can route them. Templates keep root-relative file URLs. An image the resize pipeline cannot process, such as an SVG, gives its original URL for every size. A file whose catalog entry is gone is left out.

### Values by locale

`view=locales` serves clients that need every language at once or apply fallbacks of their own. A translated field is a map of the locales that have a value, each in the shape above and resolved without fallbacks; an empty map means no locale has one:

```json
{
	"fields": {
		"number": "A-17",
		"title": { "de": "Angebot" },
		"intro": {
			"en": { "html": "<p>What we do.</p>" },
			"de": { "html": "<p>Was wir tun.</p>" }
		}
	}
}
```

This goes for every field with `#[Translate]`, in either mode: a Blocks field is a map of `{columns, blocks}`, and a file whose texts alone are translated is in every locale with that locale's texts. Other fields have their plain value. Entries stay a list, with maps at the rows' translated fields. Links keep their fallbacks, so a link to a page leads to it where the page has no path in the locale. The node's `title` and `path` resolve for the request locale as in the resolved view.

## Listing nodes

`GET /api/nodes` answers with `items`, `total`, `limit` and `offset`. `POST /api/nodes/query` takes the same parameters as a JSON object, for uid lists and filters too long for a URL; lists are comma-separated in a query string and arrays in a body.

| Parameter | Meaning |
| --- | --- |
| `type` | Type handles |
| `uid` | Node uids, at most 1000; the default limit becomes their count |
| `handle` | Node handles |
| `parent` | The uid of the parent whose children to list |
| `published`, `hidden`, `deleted` | `true`, `false` or `any`; defaults `true`, `false` and `false`, but `hidden` is `any` where `uid` or `handle` names the nodes, as for a single read |
| `filter` | A [filter](#filters), JSON-encoded in a query string |
| `order` | Terms like `title`, `-changed` or `-start:date`; see below |
| `limit`, `offset` | 50 and 0 by default; at most 1000 per page |
| `fields`, `view` | As for a single node |

A list contains only nodes the client may read, whatever it asks for: anonymous clients never see an unpublished node. Records are never published, so only a client with their type's `change` permission reads them, and `published=false` or `published=any` lists them with the unpublished nodes.

`order` defaults to the title. A leading minus sorts descending; `:number`, `:date` and `:datetime` sort a content field by its type instead of as text. Builtins are `uid`, `handle`, `type`, `title`, `created`, `changed`, `published` and `hidden`; `position` follows the manual order among siblings. The uid breaks ties, so pages stay stable.

### Syncing

`changedSince=2026-10-24T08:00:00Z` starts a sync. The response lists what changed after that time, oldest change first: nodes that pass the state filters come as `items`, while nodes of the readable types that no longer pass them, because they were unpublished, hidden or deleted, come under `removed` with only their `uid`, `type` and `changed`, for the client to drop. A client that reads only live nodes learns nothing of records, not even under `removed`. `limit` counts both, and the response adds `cursor` and `more` instead of `total` and `offset`. While `more` is true, ask again right away with `cursor=` in place of `changedSince`; once it is false, keep the cursor and send it next time to get what changed since. A client keeping a copy, such as a static site build, needs nothing else.

A sync takes the other listing parameters but `order` and `offset`: it runs in change order, to the microsecond, with the uid breaking ties, so nodes changed at the same moment are neither skipped nor repeated. A change is stamped when it is written, not when its transaction commits, so a long-running write can commit behind a cursor that already passed its time; a client that must not miss such a change starts a new sync from an earlier time now and then.

### Filters

A filter is an object whose members must all hold. A member maps a field to a value, meaning equality, or to operators:

```json
{
	"or": [
		{ "type": "global-topic", "tenant": "t1" },
		{ "type": "local-topic", "tenant": "t1", "tutorial": { "in": ["a", "b"] } }
	]
}
```

| Operator | Meaning |
| --- | --- |
| `eq`, `ne` | Equal, unequal; also against null |
| `lt`, `lte`, `gt`, `gte` | Comparisons |
| `in`, `nin` | In a list of strings or numbers, or not |
| `like`, `ilike` | SQL patterns with `%` and `_`, case-sensitive or not |
| `exists` | Whether a content field has a value; true or false |
| `null` | Whether a builtin or field is null; true or false |

`and` and `or` take lists of filters, `not` takes one. A content field compares its effective value in the request locale; `title.de` reads one locale. Builtins are `uid`, `handle`, `type`, `parent`, `published`, `hidden`, `created`, `changed`, `routable` and `renderable`; `path`, `path.<locale>`, `references` and `references.<field>` work as in the [query language](content.md#frontend-queries). Values are data and need no quoting; the filter compiles directly into Finder conditions. PHP code can use the same filters through `Finder\Nodes::match()`.

## Writing nodes

Writes send JSON in the source view: `content` maps fields to their stored values without the field class, and `handle`, `parent`, `published`, `hidden` and `paths` set the node's members. The derived members of a read, such as `title` or `changed`, are ignored, so a node read with `view=source` can be written back as it is. Unknown members and unknown fields are refused, and so are `published` and `hidden` for a record. Writes are attributed to the token's user and go live; the response is the written node, in the view the request's `view` names, with its `ETag`.

```json
{
	"type": "article",
	"published": true,
	"paths": { "en": "/offer" },
	"content": {
		"title": { "value": { "en": "Our offer", "de": "Unser Angebot" } },
		"intro": {
			"value": {
				"en": { "format": "cosray-richtext", "version": 1, "doc": "…" }
			}
		}
	}
}
```

`POST /api/nodes` creates a node of the named `type` and answers `201` with a `Location`; it may choose the `uid`, which answers `409` when taken. A uid is up to 64 letters, digits, dashes, underscores and dots, starting and ending with a letter or digit and without two dots in a row. Fields it leaves out start with their defaults, paths it leaves out are generated from the type's route. Creating needs the type's `create` permission.

A new or changed `parent` must be of a type that allows the node's type among its `children`, as `GET /api/types` lists them; another answers `422`, an unknown one `400`. A node already below a parent that does not allow it can be written as long as its `parent` stays the same. A node cannot move below itself or one of its descendants either, which also answers `422`.

`PUT /api/nodes/{uid}` creates the node when the uid is free, which saves a client that keys its own records by uid the round trips of reading, failing and creating. Otherwise it replaces the content: fields the body leaves out return to their defaults, while members it leaves out keep their values. Changing the type or the uid answers `409` or `400`.

`PATCH /api/nodes/{uid}` takes a [JSON Merge Patch](https://www.rfc-editor.org/rfc/rfc7396) as `application/merge-patch+json` or `application/json`: objects merge, `null` removes a member, and lists replace. `{"content": {"title": {"value": {"de": "Neu"}}}}` changes only the German title, `{"paths": {"de": null}}` drops the German path so it is generated again, and `{"published": false}` takes the node offline. Like a replacement, a patch drops stored values of fields the type no longer has; the node's history keeps them.

With [`?locales=`](#requests-and-responses) a write keeps to the named locales. A `value` or a path for another locale answers `422`. What is stored for the others stays: `PUT` replaces the named locales' values and returns only them to the defaults, and a patch that drops a field or its `value` drops what they hold of it. This goes for each field's `value` by locale. What a value holds inside is written whole, such as the rows of an entries field or the texts of an image in a field without `#[Translate]`.

Replacing and patching need the type's `change` permission, deleting its `delete` permission; deleting a node with children answers `409` unless `?children=true`, which needs only the permission for the node itself. A locked node answers `409` to every write and to deleting, as does deleting a subtree that holds one; a deleted node answers `404`.

### Concurrent writes

Every node response carries an `ETag` that changes with each change to the node, an editor's working copy included; a write that changes nothing keeps it. A `PATCH` of a node with a working copy patches both and keeps the copy up to date with the main version. Send it as `If-Match` to have a write fail with `412` when the node changed since it was read; `If-None-Match: *` makes a `PUT` create only. Writes to one node take turns, and each checks its precondition once it is its turn, so of two writes sent with the same tag only the first succeeds. A `PATCH` merges into the node as the earlier write left it. Lists carry no tags.

An editor may hold a working copy of a published node in the panel. A `PATCH` applies to the main version and to that copy alike, so publishing it later does not undo the API's change; a `PATCH` that takes the node offline makes the patched copy its main version instead, as only a published node holds one. A `PUT` answers `409` while a working copy exists, because replacing the content would leave the copy behind.

## Search

`GET /api/search?q=…` runs a [full-text search](fulltext.md) in the request locale over what the client reads: nodes with an active URL, and nodes of the types it may change with or without one, records included. Like a listing, it returns published nodes unless `published` asks otherwise; a record has no publication, so `published=any` finds it. Results are ordered by relevance unless `order` names another order. It takes the listing parameters and adds `search` to each item: its `score` and a `snippet` of escaped HTML with the matches marked.

## Routing

`GET /api/route?path=/de/angebot` resolves a URL path the way the website does, so a headless frontend can route its own URLs: it answers `{"node": …}` with the published node at that active path, read in the path's locale unless `?locale=` names one, or `{"redirect": "/de/neu"}` when the path is one the node no longer uses. The website serves any published node with a path, whatever its type, unless the type declares a read permission of its own, and so does this endpoint; `404` means nothing answers there. The path is the node path, without `app.url_prefix`.

Requesting a page URL itself with `Accept: application/json` answers with the same node representation, unless the node implements `Cosray\Contract\Json` to compose a payload of its own; see [rendering and HTTP hooks](content.md#rendering-and-http-hooks).

## Menus

`GET /api/menus/{handle}` answers with the menu's `items` as the website renders them: hidden items left out and `children` items expanded into the nodes they list. Each item has `id`, `type`, `title`, `href`, the linked `node` uid, `target`, `image`, `class` and its `children`. `GET /api/menus` lists the handles with their descriptions.

## Assets

`GET /api/assets/{uid}` answers with a catalog entry: `uid`, `url`, `filename`, `kind`, `mime`, `bytes`, `width`, `height`, `alt` and `title` in the request locale, `caption` as `{html}` or null, `attribution`, `focal`, and `sizes`. It needs no permission, as its file is public anyway.

`GET /api/assets` lists the catalog, newest first, and takes `kind` (image, video, audio, document), `q` matching the filename and the catalog's texts, `status` (`unused`, `no-alt`), `since`, `limit` and `offset`; it needs `read-nodes`. `POST /api/assets` uploads the multipart field `file`, needs `edit-nodes`, and takes an optional `type` (image, video or file, read off the file otherwise) and `meta`, JSON with `alt`, `title` and `caption` maps and an `attribution`; a caption is plain text or a [caption document](richtext-format.md#captions). It answers `201` with the new entry, `200` with the existing one when the catalog already holds the same bytes, and `422` when the file is refused.

`PATCH /api/assets/{uid}` changes the texts and focal point named in a JSON body and leaves the rest: `alt`, `title` and `caption` as maps by locale, `attribution`, and `focal` as `{x, y}`; null clears one. `DELETE /api/assets/{uid}` deletes an asset nothing uses and answers 204; one in use answers 409 with what uses it in `usedBy`. Both need `edit-nodes`.

## Previews

A headless frontend can show an editor's unpublished working copy. Name its preview route, and the panel's preview opens it instead of the site's own `/preview` page:

```php
'api.preview' => 'https://www.example.com/preview?uid={uid}&token={token}&locale={locale}',
```

The panel fills in the node's `uid`, the content `locale`, and a `token` that is valid for an hour and for that node only. The frontend reads the working copy with `GET /api/nodes/{uid}?preview={token}`, published or not, without an API token, with the unsaved edits of the editor who opened the preview on top; responses are never cached. A forged, expired or foreign token answers `401`. Tokens are signed with `app.secret` and stored nowhere; without the secret, the panel keeps the site's own preview. The frontend has to allow the panel to frame it.

## Webhooks

Webhooks tell other systems that content changed, such as a static site build or a cache in front of the API. They fire for every change, through the panel, the API or PHP code, once it is committed; a write that changes nothing fires none:

```php
'webhooks' => [
    ['url' => 'https://build.example.com/hook', 'secret' => $secret, 'events' => ['node.*']],
],
```

Events are `node.created`, `node.updated` for a write to the main version, publishing, listing and moving included, `node.draft` when an editor's working copy is saved or dropped, and `node.deleted`. A write fires each event once, however many changes it makes, and a creation fires only `node.created`; `events` takes names, `node.*` or `*`, the default. Each event is a `POST` of `{"id", "event", "at", "uid", "type"}` with `X-Cosray-Event` and `X-Cosray-Delivery` headers; with a `secret`, `X-Cosray-Signature` carries `sha256=` and the HMAC-SHA256 of the body. Read the node through the API for its new state.

Each event becomes one job per hook on the [job queue](queue.md), under the name `webhooks`, pushed in the write's transaction: it exists only if the write commits, also when site code wraps the write in a transaction of its own or makes it in a job or a console command. By default, a request runs due jobs once its response is sent. A delivery waits two seconds for the connection and five in all. Without a response, or with a server error, a timeout (`408`) or a rate limit (`429`), it runs again later like any job, and is logged as a warning; a hook that answers with another client error fails it at once. Retried events can arrive out of order, so compare their `at`. Deliveries give up after their last attempt, so a hook that needs every change should also sync with [`changedSince`](#syncing) now and then.

## Embedded editing

An application can frame the panel's editor for its own users, limited to the node and fields it needs. Allow its origin first; the panel answers every page with `Content-Security-Policy: frame-ancestors 'self'` and the origins listed here:

```php
'panel.embed' => ['https://admin.example.com'],
```

The application's server hands its user over with the user's API token. `POST /api/handoff` takes one of three bodies and answers `201` with `{"url", "expires"}`; `url` is absolute, and `expires` says by when it must be opened:

```json
{"edit": "k3x9a2", "fields": ["title", "intro"], "locales": ["de", "en"], "locale": "en"}
{"create": "article", "content": {"title": {"value": {"en": "Draft"}}}, "locales": ["en"]}
{"next": "/node/k3x9a2"}
```

`edit` opens the editor of a node the user may change; `create` opens a new node of a type the user may create, with `content` filled in. `content` uses the [source view](#writing-nodes) of a write, and every `value` is a map by locale, `zxx` for a field without translations. The user can change these values in the editor, except those of fields it does not show, hidden ones and those outside `fields`, and of `#[Immutable]` fields: they are stored as given. `fields` limits the fields the editor shows and saves. `locales` names the content locales it shows, as [`?locales=`](#requests-and-responses) does for a request: their order is the one values fall back along, a required value is needed in the first of them instead of the default locale, and a save leaves the other locales as they are. Both default to all. `locale` names the one of them the editor opens in, as for the language the user reads in the application; without it, the editor opens a new node in the first and an existing one in the locale the browser showed last. An unknown node answers `404`, a locked one `409`, and unknown fields, locales or values `400` or `422`. Without `panel.embed`, `edit` and `create` answer `400`.

`within` limits the nodes the session reads to those a [filter](#filters) matches, for an application that keeps the content of its users apart, say by a field that names the owner:

```json
{ "edit": "k3x9a2", "within": { "owner": "acme" } }
```

The editor's pickers for a linked page and for references then find only matching nodes and show no other node's title, and `edit` answers `404` for a node outside the filter. An application that sends the filter with every handoff is so held to it, even where it did not check a uid itself. `create` is not checked, as the application gives that content. A node without the filter's field does not match, and a link to a node outside the filter stays stored as it is. An empty or malformed filter answers `400`.

`"library": false` keeps the editor from browsing the media library, for an application whose users should not see each other's files: the catalog is one for all who edit. Its controls then only upload, also where a link or a video's picture would be picked from the library, and a file uploaded a second time is stored once. It defaults to `true`; anything but a boolean answers `400`.

`"pages": false` keeps the editor from linking to pages, for an application whose nodes are no pages its readers reach: a link to a node renders as the node's path, which leads nowhere there. Links then go to addresses and files, and a link the text has to a page keeps its tab. It defaults to `true`; anything but a boolean answers `400`.

`"close": true` adds "Save and close" next to Save, for an application that closes its frame once the user is done. A save or creation from that button posts its `cms-ok` with `close: true`, and only once it succeeded, so a refused save keeps the editor open. It defaults to `false`; anything but a boolean answers `400`.

`"fit": true` tells the editor that the application sizes its frame to the height [`cms-resize`](#embedded-editing) reports. Such a frame is as low as the editor's content, so only its width picks the [compact layout](panel-styles.md#layout-and-scrolling): a short form keeps the full one. Rich text fields grow with their text instead of stopping at a share of the frame's height, which would be one of their own, and their toolbar stays in view while the fields scroll. It defaults to `false`; anything but a boolean answers `400`.

`"publish": false` leaves publication to the application, which publishes nodes and takes them offline through the API, for instance with `PATCH` and `{"published": true}`. A save then writes the node's main version, which visitors see while the node is online, and leaves the node online or offline as it is. A node created in the editor starts offline. The editor's head shows whether the node is online or offline, unless its type is a record. It defaults to `true`, a save then publishing the node; anything but a boolean answers `400`.

`"title"` names the node in the editor's head as the application names what its user edits, say "Carado T338 – Description" for a node that holds the texts of one of the application's records, whose own title means nothing to that user. Without it the head shows the node's title; anything but text answers `400`.

`"scheme": "light"` or `"dark"` shows the editor in the colour scheme of the application around it, which otherwise follows the system's: a light application would frame a dark editor on a system set to dark. Anything else answers `400`. To match the application's look as well, style embedded editors with a [theme](panel-styles.md).

The frame loads `url`, which starts with `app.url` where that is set, else with the scheme and host of the request: set `app.url` when the application's server reaches the API under another address than browsers reach the panel. The frame's address carries the key of a session of its own, `{panel}/~{key}/…`, which every request inside the frame keeps, so the editor needs no cookie and works when the application runs on another site, where browsers withhold third-party cookies. It does not touch a panel session the user has in the same browser. The session reaches only the node it was opened for: a created node, once it exists, in place of the type. Another address below the key shows a page that says the editor cannot show it, with a button that posts `cms-cancel`. It must be opened within five minutes, ends after an hour without a request, which the open editor sends every five minutes, and lasts eight hours at most. Its key is a credential: panel pages send `Referrer-Policy: same-origin` and embed pages `Cache-Control: no-store`, but the web server's access log records it.

The embedded editor renders without the panel's masthead and navigation, and saves into the main version, which the application reads, never into a draft. A save publishes the node unless the handoff said `"publish": false`. The frame posts `{type, uid}` to the allowed origins: `cms-dirty` and `cms-pristine` as unsaved changes come and go, `cms-ok` after a save or, with `created: true`, after creating, `cms-cancel` when the user cancels or presses Escape outside an open menu or dialog, and `cms-unauthorized` once the session is over. Check `event.origin` before acting on a message.

`cms-resize` carries `height`, the CSS pixels the editor needs to show its content without scrolling, and comes again whenever that changes. A host that sizes its frame by it clamps the height to the room it has: past that, the fields scroll below the editor's head, which stays in view. While a menu of the editor is open, the height reaches below it, and while a dialog is open, it is the screen's, since neither can reach outside the frame. A frame narrower than 40rem shows the editor's compact layout, which scrolls as a whole, and so does a frame lower than 30rem unless the handoff said `fit`.

An open editor learns that its session is over from its next request, a save or the one that keeps the session alive. It stays as it is and says so in a dialog, so the user can still copy unsaved text. A frame that loads after the end shows a page that says so, and its `cms-unauthorized` carries `uid` null. Hand the user over again to reopen the editor; loading the new `url` discards what the old frame held.

`next`, or neither member, gives a sign-in link instead: it opens a panel session with a cookie once, within five minutes, and goes to `next`, a path inside the panel, or the panel's start page. Open it in a tab of its own; a frame on another site does not get the cookie.

`edit` and `create` need the permission `embed` or `panel`, a sign-in link needs `panel`; a user with neither answers `403`. The default roles hold `panel`. Users of the application who should edit embedded and never enter the panel get a [role](application.md#users-roles-and-permissions) with `embed` instead: they cannot sign in, get no password reset mail, and a sign-in link refuses them.

```php
$app->role('member', 'Member');
$app->allow('role:member', 'embed', 'read-nodes', 'edit-nodes');
```
