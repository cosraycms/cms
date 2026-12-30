# Content models

This guide describes current node and value behavior. The implementation lives in [Node/](../src/Node/), [Field/](../src/Field/), [Value/](../src/Value/), and [Finder/](../src/Finder/); these APIs are still evolving.

## Nodes and fields

Nodes are plain PHP classes with typed field properties and schema attributes. They need no base class; constructor dependencies are autowired.

```php
use Cosray\Field\Blocks;
use Cosray\Field\Text;
use Cosray\Schema\Label;
use Cosray\Schema\Required;
use Cosray\Schema\Route;
use Cosray\Schema\Translate;

#[Label('Article'), Route('/articles/{title}')]
final class Article
{
    #[Label('Title'), Required, Translate]
    public Text $title;

    #[Label('Content'), Translate]
    public Blocks $content;
}

$app->node(Article::class);
```

`#[Route]` makes a type routable. Its handle derives from the class name unless `#[Handle]` supplies it; the renderer defaults to that handle unless `#[Render]` overrides it. `#[Children(...)]` declares allowed direct child types, one class or a list, defaulting to none; `sortable: true` lets editors arrange them (see [manual order](#manual-order)). The panel, the [API](api.md#writing-nodes) and `Node\Writer` refuse to create a node below a parent whose type does not allow it, or to move it there; a node already stored below such a parent stays editable. No write puts a node below itself or one of its descendants. `#[Drafts(false)]` saves edits of a type to its main version at once, without a working copy, for data such as picklists, settings or imported entries; such a node still goes online and offline (see [working copies](#working-copies)). `#[Record]` marks a type whose nodes are private data rather than published content, like form submissions: the panel saves them directly, without a working copy or publication, and a record cannot also be routable or renderable, nor declare `#[Drafts]` or `#[Drafts(true)]`. A record is never published, so only its type's `change` permission reads it (see [publication](#publication)): published, a submission would be readable by any client that reads live nodes and by any site query across all types. [Schema attributes](../src/Schema/) and [node schema construction](../src/Node/Schema.php) define the supported metadata.

Inside a node class, fields expose their value through `value()`. Templates receive a `Cosray\Node\Wrapper`, whose field properties are already `Value` objects. String conversion uses the field's escaped or rendered output, which templates print as is; `raw()` returns the raw value. See [views and errors](application.md#views-and-errors) for how templates escape. [Blocks](blocks.md), [richtext](richtext-format.md), and [media](media.md) have their own rendering behavior.

### Embedded fields

Reusable classes implement `Cosray\Contract\Embedded`. A typed property embeds their fields; `#[Fieldset]` optionally groups them in the panel.

```php
use Cosray\Contract\Embedded;
use Cosray\Field\Text;
use Cosray\Schema\Fieldset;
use Cosray\Schema\Label;

final class Details implements Embedded
{
    #[Label('Summary')]
    protected Text $summary;
}

final class Page
{
    #[Fieldset, Label('Details')]
    protected Details $details;
}
```

The object graph is nested, but stored keys, route placeholders, form names, and wrapper field access stay flat: `summary`, `{summary}`, and `$node->summary`, not `details.summary`. Flat names must be unique across the owner. Embedded public behavior is accessible through the embedded object.

Constructors run before fields are hydrated. `Cosray\Contract\Init::init()` runs after hydration, with embedded hooks before the outer hook. Embedded objects are transient; recursive embeds, containing-node injection, and shared embedded services are not supported. Entries and block schemas reuse embedded declarations, but do not instantiate embedded objects or run their hooks.

Title resolution prefers an outer `Cosray\Contract\Title::title()`, then an explicit `#[Title]` field or embedded provider, then one automatic embedded `Title` provider, then a flattened `Text $title`. Multiple explicit sources or automatic providers are ambiguous. See [Title\Resolver](../src/Title/Resolver.php).

### Translation and dates

`#[Translate]` uses symmetric translation. Media fields share their file list and translate metadata. `#[Translate(TranslateMode::Asymmetric)]` gives each locale its own payload. For blocks, the distinction also determines whether sub-fields translate; see [block translation](blocks.md#translation). Changing an existing blocks field's mode requires a content migration. Required asymmetric fields require the default locale, not every fallback locale.

Declare editorial text, such as titles, teasers and content blocks, with `#[Translate]` from the start, even on a site with a single locale. Its values are then stored under their language rather than as neutral `zxx`, and a second locale later needs no change to the schema: a blocks field cannot change its mode without a content migration. Keep values that do not depend on language neutral, such as names, numbers, dates, references and page links, so that a second locale does not list them as missing translations.

`DateTime` stores UTC RFC 3339 with whole-second precision, such as `2026-08-05T12:00:00Z`; writes with other RFC 3339 offsets normalize to UTC. `meta.timezone` controls panel input and display, defaulting to UTC. `Date` and `Time` stay local values without offsets.

### Entries and references

An `Entries` field uses `#[Allows(Row::class, ...)]` to choose node-style row schemas. Stored rows have `uid`, FQCN `type`, and `fields` under one neutral `value.zxx` list. Entries are structured content, not page fragments: iterate their rows and render the fields needed; string conversion throws. See [entry editing and save semantics](controls.md#entries).

A `Reference` field stores an ordered neutral `{uid}` list. `#[Limit(max: 1)]` makes it single; `#[Pick(...)]` constrains eligible types, content predicates through `where`, and publication/visibility through `published` and `hidden`. Defaults include any publication state and hidden nodes, but not soft-deleted nodes. Read `uids()` or `uid()` and resolve through `$cms->node->byUid($uid)`. Eligibility is derived server-side from the field schema, not from client-supplied filters. See [Reference](../src/Field/Reference.php) and [Pick](../src/Schema/Pick.php).

### Links

A `Link` field stores one target: an address, a page or a file, with an optional new tab and `rel`. It is the link a [richtext link](richtext-format.md#links) or an [image's link](media.md) stores, so it is validated, resolved and indexed the same way. It holds no text; a block that needs a label declares a `Text` next to it.

```php
use Cosray\Field\Link;
use Cosray\Field\Text;

#[Label('Button')]
final class Button implements Block
{
    #[Label('Label'), Required, Translate]
    protected Text $label;

    #[Label('Target'), Required]
    protected Link $target;

    public function render(BlockValue $block, RenderContext $ctx): string
    {
        return (string) $block->target->a($block->label, class: 'button');
    }
}
```

A link is neutral by default, as a page link follows the visitor's language; `#[Translate]` gives each language its own target, falling back like text. `a()` wraps content in the `<a>` and returns it alone when there is no target or it is gone; a string is escaped, a value or `Markup` printed as it is. `url()` returns the address or an empty string, `attributes()` the `<a>` attributes, `node()` the linked page's uid and `asset()` the linked file. See [Field\Link](../src/Field/Link.php) and [Value\Link](../src/Value/Link.php).

### Writing a field type

A field type extends [Field](../src/Field/Field.php), implements `structure()`, `shape()` and `value()`, and usually overrides `control()`:

- `structure()` returns the stored data for a new value: `type`, the class name, and `value`, a locale map with `zxx` for a neutral field. `getSimpleStructure()`, `getFileStructure()` and, with `Capability\IsTranslatable`, `getTranslatableStructure()` build the usual maps.
- `shape()` validates submitted data. `addType()`, `zxxShape()` and `addMeta()` add the common parts; `isRequired()` reflects `#[Required]`.
- `value()` returns a [Value](../src/Value/Value.php) subclass. Its string conversion is the HTML templates print, so it escapes; `json()` is the [API representation](api.md#resolved-values) and `raw()` the stored value.
- `control()` names the editor, by default a text input. `Control::element('acme-place', 'acme-maps/place.js')` loads a plugin's own [element control](controls.md#element-controls).

When the stored data points to files or pages, the static `references()` returns their uids. They feed the [reference indexes](media.md#reference-indexes), which keep a used file from being deleted, and asset preloading; the editor's control receives those files' catalog data. `#[Translate]` needs `Capability\Translatable`; other attributes need the capability their handler checks for. [Field\Link](../src/Field/Link.php) and [Field\Color](../src/Field/Color.php) are small examples.

## Programmatic creation

`Node\Writer` prepares and creates nodes without an HTTP request. Pass field values to `prepare()`; use the returned `Node\Prepared` to set the UID, handle, publication state, parent, or localized paths. A node whose constructor asks for the `Request`, like one handling a form, gets a stand-in that throws once it is used.

```php
use Cosray\Actor;
use Cosray\Node\Writer;

$writer = new Writer($context, $cms, $types);
$prepared = $writer->prepare(Article::class, [
    'title' => ['en' => 'Imported article'],
])->published()->path('en', '/articles/imported');

$writer->create(
    $prepared,
    actor: new Actor($lastEditorId),
    creator: new Actor($originalAuthorId),
    created: new DateTimeImmutable('2016-01-02T03:04:05Z'),
    changed: new DateTimeImmutable('2020-07-08T09:10:11Z'),
);
```

The actor identifies the last editor and defaults to `Actor::system()`. The creator defaults to that actor. Both refer to existing Cosray user IDs; resolving legacy users and choosing a fallback is the caller's responsibility.

`created` and `changed` independently accept optional `DateTimeInterface` values. Supply an explicit timezone when constructing dates from legacy strings. Offsets and microseconds are preserved as instants in PostgreSQL; each omitted date defaults to the current database transaction time, as in ordinary creation.

These overrides apply only to the node's initial insert: its `created` [event](#history) takes `created`, and `changed` and `edited` take `changed`. Paths and handles use the actor and current database timestamps. Later saves keep the original creator and creation date, record a `saved` event for their actor and move `changed`, `edited` and the editor. Import steps that subsequently edit a node therefore also update its last-editor metadata. A save that changes nothing writes nothing: no event, the dates and the editor stay as they are, and no webhook fires. A change of only the handle or a URL path changes the main version as well.

`publish()` and `unpublish()` take a node by its UID, for jobs, commands and other code without the editor:

```php
$writer->publish($uid, new Actor($userId), cause: ['source' => 'acme-import']);
$writer->unpublish($uid, new Actor($userId));
```

`publish()` applies the [working copy](#working-copies), if the node has one, and brings the node online, as publishing in the editor does. `unpublish()` takes it offline; a working copy becomes its main version first. Both return whether anything changed and check no permissions; a record and an unknown UID throw, and so does applying the working copy of a locked node. The optional cause is stored with the [events](#history) the call records.

The lower-level `Node\Store::create()` accepts the same optional `creator`, `created`, and `changed` arguments after its required actor. Historical metadata is not accepted through the content payload or ordinary `save()`/`apply()` methods. No schema migration is required.

## Route templates

`#[Route('/articles/{title}')]` applies to all locales; a locale map such as `#[Route(['en' => '/articles/{title}', 'de' => '/artikel/{title}'])` generates only the listed locales. `sitemap: false` keeps a type's nodes out of the [sitemap](application.md#search-engines) while they stay reachable at their paths.

| Placeholder | Resolves to |
| --- | --- |
| `{uid}`, `{handle}`, `{fieldName}` | Current node identity or field value |
| `{parent}` | Required direct parent's active URL path |
| `{parent?}` | Direct parent's path, or an empty segment when no parent is selected |
| `{parent.fieldName}` | Direct parent's field value |
| `{parent(n)}`, `{parent(n).fieldName}` | Ancestor path or field, 1-based, up to depth 5 |

Parent path shortcuts reuse persisted paths without slugifying them. Fields resolve through the locale fallback chain and then neutral values; parent paths follow the locale fallback chain. Slash joins are normalized. `{parent?}` makes the relation optional, not the selected parent's path: a selected parent without a usable path still fails strict generation.

Field values, UID, and handle are slugified. Transformers include `lowercase`, `uppercase`, `titlecase`, `keepcase`, `dashes`, and `underscore`, with chains such as `{title|uppercase|underscore}`. Default output is lowercase with dashes. ICU folding uses the language supplying the field value, so German `Gebühren` becomes `gebuehren`; a neutral value uses the language of the path being generated. `keepcase` preserves the folded case, not arbitrary Unicode. Transformers do not apply to parent-path shortcuts; optional ancestor and optional parent-field syntax are unsupported.

[RoutePathGenerator](../src/Node/RoutePathGenerator.php) serves both strict persistence and lenient panel previews. Unresolved previews show friendly placeholders; they do not guarantee a valid save. Explicit paths take precedence over generated ones, and changing a parent's path does not cascade regeneration to its children. A path a node no longer uses answers with a permanent redirect to its active path, query string included. [RoutePathGeneratorTest](../tests/Unit/RoutePathGeneratorTest.php) covers the grammar and edge cases.

## Collections and queries

Collections are plain classes that describe panel listings. Attributes configure them; they need no base class:

```php
use Cosray\Schema\Blueprints;
use Cosray\Schema\Label;
use Cosray\Schema\Listing;
use Cosray\Schema\Types;

#[
    Label('Articles'),
    Types(Article::class, ArticleSeries::class),
    Blueprints(ArticleSeries::class),
    Listing(children: true),
]
final class Articles {}
```

`#[Types]` names the node types a collection lists, as classes or handles. The panel lists them in any state, unpublished and hidden entries included. `#[Blueprints]` names the types editors can create at the top of the listing. Hierarchy listings show roots and expand direct children. A row offers to create the child types that its node's `#[Children]` allows and the collection lists, so blueprints are often a subset of the listed types. The panel search matches each entry's UID and title, the [columns that search](#searching-columns), type by default, and its [full-text document](fulltext.md#combined-with-a-field-search) where its type opts fields in; each word of a query may match in a different one. While searching, hits rank by relevance until a column is chosen, searched columns mark the words they show, and a hit shows where its document matched unless those columns show every word. Where the type column searches, a word that names a type with hits offers that type's filter in its place. In a hierarchy listing, a search or filter lists its matches from every level as a flat list, each after its ancestors' titles; in a parent's children view it stays on that parent's children. A [status column](#status-columns), after the title unless placed elsewhere, shows each entry's [stages](controls.md#editor-status) as icons, with badges for hidden and locked entries where `#[Listing(hidden: true, locked: true)]` asks for them. Filters above the list narrow it to entries with a draft, the user's own changes, or unpublished entries, each with its count; the draft filter needs entries of a type with drafts and the unpublished filter entries with publication, so a collection of records offers only the user's own changes. A listing whose entries span more than one type also offers a type filter, listing each type with its count. A search keeps the chosen filters. Bulk actions publish and unpublish entries, and publishing can also apply the drafts of the types that keep them; a collection without entries with publication leaves these actions out, and they skip records. Further [collection schema attributes](../src/Schema/) set the label, handle, icon, badge, permission, visibility, and navigation order. `#[Permission('…')]` leaves a collection out of the rail for users without that permission, as `permission()` does for a [rail link](application.md#panel-pages-and-navigation); the listing itself does not check it.

Behavior is opt-in through [contracts](../src/Contract/). `Entries` narrows the finder the panel prepares, which covers nodes in any state and is already limited to the collection's `#[Types]`. A collection implementing `Entries` may omit `#[Types]` to narrow all nodes; registering a collection that declares neither fails at boot. `Columns` replaces the default listing columns. Only collections implementing a contract are instantiated, through the container, so their constructors can take autowired services such as `Cms` or `Config`:

```php
use Cosray\Contract\Entries;
use Cosray\Finder\Nodes;
use Cosray\Schema\Types;

#[Types(Alert::class)]
final class Alerts implements Entries
{
    public function entries(Nodes $nodes): Nodes
    {
        return $nodes->filter('ignore=false');
    }
}
```

The first entry of the content rail is a built-in collection, [AllContent](../src/Collection/AllContent.php): every node of every type, the latest change first. `panel.all_content => false` leaves it out, and its address is then not found. The rail starts with the site's own first entry instead, which the masthead's content link opens. To place it elsewhere, leave it out and register it like any other collection, as in `$app->section('System')->collection(AllContent::class)`.

### Columns and panel ordering

The default listing shows title, the [status column](#status-columns), type, the [editor](#user-columns), and last changed. Its initial order is title ascending. Where `#[Types]` names a single type, the listing leaves out the type column, `Column::type()`, since every row would show the same. Created is an opt-in column; type and editor have no built-in display-name sort. In Finder filters and orders, `type` and `editor` mean type handle and editor UID, not the labels displayed in those columns.

`#[Types]` and `entries()` define collection membership. The panel replaces any Finder `order()` set in `entries()` with the selected column order, before applying pagination. Declare the panel's initial order on a column, not in `entries()`.

A collection implementing `Columns` declares its own columns. `Column::defaults()` returns the default title, type, editor, and last-changed columns, so `[...Column::defaults(), $column]` extends them.

The factory decides what a column shows:

| Factory | Shows |
| --- | --- |
| `Column::text($title, $field)` | a field (an option by its label), a meta value like `meta.name` (the type's translated label), or a closure's result, as text |
| `Column::type()` | the entry's type by its translated label |
| `Column::number($title, $field)` | the same as a number, right-aligned |
| `Column::date($title, $field)` | the same as a date |
| `Column::dateTime($title, $field)` | the same as a date and time |
| `Column::changed()`, `Column::created()` | when the entry was last changed or created, sortable latest first |
| `Column::editor()`, `Column::creator()`, `Column::user()` | a [user](#user-columns) |
| `Column::status()` | the entry's [stages](#status-columns) |

`type()`, `changed()`, `created()`, `editor()` and `creator()` take an optional title and default to a translated heading. Text, number, date and user columns take `bold()` and `italic()`. Numbers, dates and times follow the panel language and the user's region, see [users, roles and permissions](application.md#users-roles-and-permissions); a number keeps every decimal it was stored with.

A column declares its own allowed sort key, order fields, and initial direction. Without `fields`, the key is also the order field, ordered as the column's kind: numerically in a number column, by date or instant in a date or date-time column, and as text otherwise. Meta values like `meta.created` keep their native order. Without `direction`, the initial direction is ascending. `default: true` makes a column's sort the listing's initial order; without a flagged sort, the listing starts in the first sortable column's order:

```php
use Cosray\Column;
use Cosray\Finder\SortField;
use Cosray\Node\Wrapper;

public function columns(): array
{
    return [
        Column::text(__('Name'), static fn(Wrapper $node): string =>
            $node->lastName . ', ' . $node->firstName
        )->bold()->sort('name', fields: ['lastName', 'firstName']),
        Column::changed()->sort('changed', direction: 'desc', default: true),
        Column::editor(),
    ];
}
```

Both fields in a compound sort follow the selected direction. UID ascending is appended as a unique final tie-breaker, not offered as a default user-facing sort. This makes pagination deterministic for unchanged data with equal names or dates.

A number, date or date-time column orders by its kind on its own; explicit fields declare other orders, like a text column of numbers or a compound sort:

```php
Column::number(__('Amount'), 'amount')->sort('amount');
Column::date(__('Publication date'), 'date')->sort('date', direction: 'desc');
Column::dateTime(__('Start'), 'start')->sort('start', direction: 'desc');
Column::text(__('Code'), 'code')->sort('code', fields: [SortField::number('code')]);
```

#### Searching columns

The panel search always matches the UID and the title, whatever column shows it, and the type column by default; `search()` adds another text or number column. Without arguments it searches the column's field; a closure's column names the [Finder fields](fulltext.md#combined-with-a-field-search) it shows, as `uid`, `title`, `type` or content field paths. `search(false)` leaves out the type column. The full-text document is searched wherever a type opts fields in:

```php
Column::text(__('Code'), 'code')->search();
Column::text(__('Venue'), static fn(Wrapper $node): string => $node->venue->city)->search('venue.city');
Column::type()->search(false);
```

A column searched this way matches words by the rules of the [combined search](fulltext.md#combined-with-a-field-search), substring matches included, so it suits identifiers, codes and names that full-text analysis does not; prose belongs in the full-text document. An option column matches both the stored value and the label it shows, while its sort orders by the stored value. A closure's column without fields, or `search()` on a meta value other than `meta.name`, `meta.uid` or `meta.handle`, is a configuration error.

#### User columns

`Column::editor()` and `Column::creator()` show the user who last changed or created the entry, as avatar and name. The avatar's initials sit on a colour fixed by the user's ID, so a rename keeps it. `Column::user()` shows a user from a closure that returns a `User`. `avatar()` shows the avatar alone, with the name as tooltip and accessible name; `name()` shows the name alone. The first column always shows the name alone because it links the entry. User columns have no sort:

```php
use Cosray\Column;
use Cosray\Node\Wrapper;
use Cosray\User;

Column::editor();                                   // "Editor", avatar and name
Column::creator()->avatar();                        // "Created by", avatar alone
Column::editor(__('Last edited by'))->name();       // name alone
Column::user(__('Owner'), static fn(Wrapper $node): ?User => $node->owner());
```

#### Status columns

The status column shows each entry's [status](controls.md#editor-status): whether it is online or offline and whether a draft waits, as marks, and the user's unsaved changes as a pill with their mark, joined to them by the same line. Without one among a collection's columns, the listing adds it after the first column. `Column::status()` places it anywhere, and naming stages splits them across columns. The first column that is not a status column links the entry and carries the hierarchy, wherever the status columns sit. Hidden and locked badges join the column that shows the main version, or else the first status column. A record's saved state counts as its main version; types without drafts, records among them, have no draft.

```php
use Cosray\Column;
use Cosray\Stage;

public function columns(): array
{
    return [
        Column::status(Stage::Main)->title(''),
        Column::text(__('Title'), 'title')->bold()->sort('title'),
        Column::changed(),
        Column::status(Stage::Draft, Stage::Mine)->title(__('Changes'))->dots(),
    ];
}
```

A status column shows the marks that hold something as icons, joined by lines. Each mark keeps its place in every row: an empty one between two others is a dotted stretch of the line. `Stage::Mine` adds the user's unsaved changes as a pill holding their mark rather than a bare mark, as the status is the same for every user and the changes belong to one. A type without [drafts](#working-copies) has no draft, and a record's saved state takes the main version's place; beside other node types the draft place stays empty, and a collection without types that keep drafts has no draft place. `fixed()` shows every mark of the column, the empty ones in grey, and `dots()` shows dots instead of icons. `title()` replaces the "Status" heading; an empty title hides it from view but keeps it for screen readers.

For dated collections, flag the `date` or `start` sort as the default as appropriate. A callback-rendered column uses the same declarations: sorting still operates on stored fields, never on a fetched page or the callback's result. `SortField::number()` supports both Number and Decimal values without PHP float conversion. Dates require `YYYY-MM-DD`; datetimes require RFC 3339 values with seconds and an offset or `Z` and sort by instant. Missing and whitespace-only custom values sort last in either direction. Arrays, objects, malformed typed values, relative dates, and non-finite numbers cause query errors rather than silently receiving a misleading order.

A column without `sort(...)` is not sortable; `sort(null)` explicitly disables it. Keys must be unique, at most one sort may be the default, and a listing needs at least one sortable column. Invalid definitions fail as configuration errors. HTTP `sort` and `dir` parameters only select declared orders; unknown keys and invalid directions return 400. Omitting the direction uses the selected column's initial direction, switching headers starts in that direction, and clicking the active header reverses it. Header navigation resets pagination while preserving the listing's other state.

When updating existing collections, move `sorts()` mappings into their columns and move `defaultDir()` into each sort's `direction`; those collection methods are no longer used. Add explicit sorts to columns that previously relied on field-name inference, and remove redundant ordering from `entries()`. A title-sorting trait is no longer needed. Replace a collection's `defaultSort()` with `default: true` on the matching column's sort. Remove dead type/editor sort markers unless handle/UID ordering is explicitly intended. Old URLs requesting removed keys, including the former default `uid` option, are invalid. Code inspecting columns reads the nullable `Column::$sort` definition instead of `sortKey()`.

Collections no longer extend a `Cosray\Collection` base class. When updating existing collections, remove `extends Collection`. Move the node types of a plain `entries()` query into `#[Types]` and remove the method, including its `published(null)` and `hidden(null)` calls. Implement `Entries` for any further narrowing; it receives the prepared finder instead of reading `$this->cms`. Move `blueprints()` into `#[Blueprints]`, and replace `searchFields()` with `search()` on the columns that show those fields. Implement `Columns` for custom columns and replace `...parent::columns()` with `...Column::defaults()`. A collection that needs services, including the CMS, takes them in its own constructor.

### Manual order

Editors can arrange nodes by hand. A parent type declares a manual order for its children, a collection one for its own top level:

```php
#[Children(Sensor::class, sortable: true)]
final class Station {}

#[Types(Category::class), Handle('categories'), Listing(children: true, sortable: true)]
final class Categories {}
```

Several child types are passed as a list: `#[Children([Page::class, Family::class], sortable: true)]`.

Every order is a scope of its own: the children of one parent, or the top level of one collection, meaning every entry of a flat listing and the root nodes of a `children` listing. A node can hold a place in several scopes, so a flat collection of all sensors can be arranged without disturbing any station's order. Children in a hierarchy listing always follow their parent's declaration. A parent's order covers all of its children, including types the current collection does not list.

A manually ordered level lists in that order whatever column is selected, and its headers do not sort it. In the tree, the headers still sort the levels without a manual order. Rows of an arranged level have a grip for dragging and move up/down buttons; see [panel keyboard](panel-keyboard.md#collection-listings) for the keys. A search or filter lists its matches in the column order and offers no moves. Moves need panel access. Reordering counts as a change to the parent or to the collection's top level, not to the moved node, and is meant to be checked that way once node permissions are enforced.

Positions are structure rather than content. A move takes effect immediately, creates no content version or history entry, and leaves `changed`, the editor, and working copies alone. Nodes nobody arranged follow the arranged ones in title order, so declaring an order changes nothing until the first move, and new nodes join at the end. A node that moves to another parent loses its place among its former siblings. A collection's order is stored under its handle; give a sortable collection an explicit `#[Handle]`, because renaming the handle loses the arrangement unless `positions.collection` is updated with it. [Positions](../src/Node/Positions.php) is the write API; the panel goes through [Listing](../src/Collection/Listing.php).

### Frontend queries

Frontend queries use [Cms](../src/Cms.php) and the [Nodes](../src/Finder/Nodes.php) builder:

```php
$latest = $cms->nodes()
    ->types(Article::class)
    ->published(true)
    ->hidden(false)
    ->order('changed DESC')
    ->limit(10);

foreach ($latest as $node) {
    $title = $node->title();
    $path = $node->path();
}

$about = $cms->node->byPath('/about');
$children = $about->children();
```

`$node->children()` returns a sortable parent's children in their manual order; an explicit `order()` replaces it. Other queries order by `SortField::position()` for the order among siblings, or by `SortField::position(Categories::class)` for a collection's order, given as its class or handle:

```php
use Cosray\Finder\Order;
use Cosray\Finder\SortField;

$categories = $cms->nodes()
    ->types(Category::class)
    ->roots()
    ->order(new Order(SortField::position(Categories::class)));
```

A position term brings its own fallback: title in the active locale, then UID.

Existing Finder string orders keep their direction and PostgreSQL null-placement behavior. For typed ordering outside the panel, pass structured terms, for example `->order(new \Cosray\Finder\Order(SortField::number('amount'), 'desc'), new \Cosray\Finder\Order('uid'))`. Structured terms put nulls last; direct Finder queries add their own tie-breaker when required.

`roots()` and `childrenOf($uid)` filter hierarchy. Finder's DSL supports comparisons, boolean expressions, lists, patterns, and field existence:

```text
published = true & hidden = false
parent = 'services'
type @ ['article', 'landing-page']
title.? ~* 'hello'
path.de = '/about'
references = 'target-uid'
references.related @ ['first-uid', 'second-uid']
```

`references` matches indexed node references, including richtext links; `references.fieldName` matches one Reference field. Comparing a reference field directly with a UID string does not match its stored list shape. `path` and `references` are reserved DSL names. See [QueryParser](../src/Finder/QueryParser.php), [QueryCompiler](../src/Finder/QueryCompiler.php), and their tests for the details.

Strings stand in single quotes, double quotes, or slashes. A backslash escapes the delimiter around the string and is otherwise part of the value, so a pattern such as `title ~ /^\d+$/` needs no doubled backslashes. Do not put values from outside, such as request parameters, into a DSL string: a quote in them ends the string and changes the query. Pass them to `match()`, which takes a [structured filter](api.md#filters) and needs no quoting:

```php
$nodes = $cms->nodes()->match(['title' => $title, 'category' => ['in' => $categories]]);
```

[Full-text search](fulltext.md) is explicit opt-in through `fulltext()`. `search()` and `searchTitle()` match words in fields; see [combined search](fulltext.md#combined-with-a-field-search) for their rules.

### Materialized titles

`title()` resolves dynamically; `label()` uses the materialized `nodes.title` locale map with a live fallback. Listings and title ordering use that map. Ordering follows the active content locale's fallback chain, then the neutral title, ignoring blank titles. It uses the locale's available PostgreSQL ICU collation, falling back to the ICU root collation or the database default. Query expressions and title indexes use the same fallback and collation policy.

A computed title depending on other nodes or external state can become stale: saving its owner refreshes it, but editing its dependencies does not. Run the app's `php run db:titles` when refreshing those titles, before `db:fulltext` when search also needs rebuilding. Sorting does not evaluate live title callbacks: a title missing from the materialized map remains absent for ordering even if `label()` can resolve it live.

`php run db:recreate-sort-index` now needs the booted application's configured locales. It creates indexes even for locales without stored titles, replaces outdated same-named definitions, and removes indexes for unconfigured locales. Run it after upgrading the title-ordering implementation or changing locale fallbacks/collation availability. Reconciliation is transactional but uses ordinary index creation, which can block writes; schedule it as an explicit maintenance operation. It does not modify content or refresh materialized titles. See [Title/](../src/Title/) for rebuild and ordering behavior.

## Rendering and HTTP hooks

Templates receive `$node` as a wrapper, with `children()`, `path()`, `meta`, and value properties. It is the node the template renders, under the same name whether the node is served as a page or embedded with `$cms->render()`, and it plays the part of `$page` in ProcessWire. Layouts and partials inherit it with the rest of the template context. `$cms->render('downloads')` resolves a handle first and then a UID for embedded rendering.

[Cosray\Contract](../src/Contract/) contains `HttpGet`, `HttpPost`, `HttpPut`, and `HttpDelete`. Their argument-free hooks run on the node's own path before CMS defaults and take over content negotiation. Without a hook, GET renders the view or returns JSON for `Accept: application/json`; other methods answer `400`. The JSON is the node in the [API](api.md#nodes)'s resolved view. A node implementing `Cosray\Contract\Json` answers with its own data instead; its `json()` receives the API serializer to compose nodes from. The duck-typed `read()` method no longer applies: move it to `json()`. `Cosray\Util\Form::body($request)` reads parsed, JSON, or urlencoded bodies where needed.

An injected [Node\View](../src/Node/View.php) renders the node's own view: `render($context)` returns a response and `output($context)` a string. `ViewContext::viewContext(Wrapper $node)` supplies additional template variables for both served and embedded rendering; explicit view context wins over hook defaults.

## Working copies

A node is its main version, the [revision](#history) `nodes` points at and materializes, and that version is online or offline: visitors, listings, menus, and search see it only while it is published. A new node starts offline. While a node is offline, the panel saves edits straight into its main version, as no visitor sees it. Once it is online, the panel saves edits into a working copy, the draft, until they are published, so visitors never see changes half done: only a published node holds a draft. A type with `#[Drafts(false)]` and a `#[Record]` have no draft and are always edited directly, so a save of a published node without drafts goes live at once. Content, handle, and URL paths are drafted. The panel words publication alike for every type: online or offline.

A type that drops its drafts, by turning into a record or declaring `#[Drafts(false)]`, may still hold working copies. Its editor shows the main version, the next direct save drops the copy, and `php run db:publications` lists such copies so they can be applied or discarded before the change ships.

Publishing takes the latest state, the draft and the editor's unsaved changes included, into the main version and online, and removes the draft. Taking a node offline makes its draft the main version first, so an offline node holds none; the version visitors saw stays in the history, from where the panel loads it back into the editor. A locked node with a draft refuses to go offline, as it refuses to be published with its draft, and `Store::save()` refuses to take a node with a draft offline, since that write cannot say what becomes of the draft. Discarding removes the draft without changing the main version. Listing is a switch of its own and leaves content and draft alone. A working copy exists only while it differs from the main version.

- `$cms->node->working($uid)` reads the working copy; `/preview/{uid}` renders it with panel access checks and the same GET dispatch.
- `Node\Store::save()` is a direct API write and does not update an existing working copy. Publishing that copy later can supersede it.
- `draft()`, `apply()`, `discard()`, and `applyDraft()` select explicit working-copy transitions; `published()` and `hide()` switch the node's state, and `published()` applies a draft before it takes a node offline. `holdsDrafts()` says whether a node keeps its edits in a draft now. `apply()`, `applyDraft()` and `published()` take an optional cause for their events.
- `meta->draft` describes pending changes; Finder's `changes` filter selects them.
- `revert($node, $revision, $locales, $actor)` copies an earlier revision into the draft of a published node, or into the main version otherwise, as a new revision.
- Duplication copies the main version, unpublished. Draft references are indexed separately; a draft's revisions stay in the history when it is applied or discarded.

See [Node\Store](../src/Node/Store.php), [Node\Drafts](../src/Node/Drafts.php), and [panel draft tests](../tests/End2End/PanelEditorDraftTest.php) for transition details.

### Publication

Whether visitors see a node, and whether listings show it, is stored apart from its content, in `publications`, with a row for every node of a type that has publication. A record has none: it is private, and its missing row keeps it out of every live query, the API's included, and out of the API's sync for clients that read only live nodes. A node without a row reads as neither published nor hidden everywhere: `published(false)`, the query language's `published = false` and the API's `?published=false` return records with the unpublished nodes, as they always have; only the panel's unpublished filter asks for a row. `meta->published` and `meta->hidden` are null for such a node. The store refuses to publish or hide a record, and the API refuses a body that sets either for one.

The rows follow a type flag known only in PHP, so a type that becomes a record, or stops being one, needs its rows deleted or created. Ship such a change with a site [migration](application.md#migrations) that does it the way the content needs. For a type that became a record:

```sql
DELETE FROM cms.publications p
USING cms.nodes n, cms.types t
WHERE n.node = p.node AND t.type = n.type AND t.handle = 'submission';
```

For a type that is published from now on, here with its existing nodes online:

```sql
INSERT INTO cms.publications (node, published)
SELECT n.node, true
FROM cms.nodes n
INNER JOIN cms.types t ON t.type = n.type
WHERE t.handle = 'article';
```

A run of `php run db:migrations` that applied migrations ends with a check: nodes whose rows do not match their types fail it and are listed by type. On PostgreSQL the whole run rolls back, so a deploy that stops there keeps the database the previous release works with. [Working copies](#working-copies) left on types without drafts only print a warning. `--test-run` checks the same without applying anything. A run with `--namespace` is checked too, so it fails while the site migration that brings the rows in line is still pending; run all namespaces together instead.

The check needs a pending migration. `php run db:publications` makes it on its own, for a deploy without one, and exits with `1` on a mismatch; left working copies only print a warning here too. With `--apply` it deletes the rows of records and creates the missing ones, unpublished unless `--publish` asks otherwise. That is meant for development: in a deploy it would decide whether a type's nodes go online, and it leaves the working copies hidden.

### History

What a node holds is kept apart from what was done to it. Every state of its content, handle and URL paths is a revision in `revisions`, written once and never changed: the main version, each saved draft and every main version before. `nodes.revision` names the main one, whose content and title `nodes` materializes for queries, and a working copy is a pointer to its revision in `drafts`, with `base`, the main revision it is up to date with. A draft whose base is no longer the main revision, after an API write for example, is stale. Each revision names its author and the revision it was edited from. Applying a working copy unchanged makes its revision main; otherwise the prepared state, with generated paths, becomes a new revision. Publication, listing, moves, trash and positions are switches and write no revision. A deferred database check fails a transaction that leaves a node's content different from its main revision's.

Every write through `Node\Store` records what it did in `events`, one row per action, with the user who did it, the time, and the revision it concerns: `created`, `saved` (the main version written directly, by the API, PHP code or for a record), `drafted`, `applied`, `discarded`, `published`, `unpublished`, `hidden`, `shown`, `moved` (with the parents in `data`) and `deleted`. A revert says so in `data`, and so does a cause the caller of a write gives. The actions of one write share its time. No database trigger keeps these books, so a write that bypasses the store records nothing and leaves `changed` alone. PHP code hears of each recorded write through a [node listener](application.md#node-listeners). There is no retention yet: revisions and events are kept.

`meta->changed` is the time of the last action other than a draft being saved or dropped, which API clients sync by. `meta->edited` is when the main version became main, with `created`, `saved` and `applied`; publishing, listing, a move or deletion leave it alone. `meta->editor` is the author of the main revision, not who applied or published it; the panel's status names who made it main. Positions and the [title rebuild](#materialized-titles) record nothing.

#### Reading the history

`$cms->node->history($uid)` reads a node's history, null for an unknown node or one in the trash. Like the store it checks no permissions; the panel, an API endpoint or a command checks them for its user.

```php
$history = $cms->node->history($uid);

foreach ($history->entries(limit: 50, before: $entryId) as $entry) {
    $entry->at; $entry->actor; $entry->actions;   // ['applied', 'unpublished']
    $entry->cause;                                // ['source' => 'revert', 'of' => 17]
    $entry->move; $entry->revision; $entry->kind; // VERSION, DRAFT or DISCARDED
    $entry->changed;                              // ['title', History::HANDLE], against $entry->previous
    $entry->online;                               // list<Period>, as far as the events tell
}

$history->versions(limit: 5);     // earlier versions, newest first
$history->lastOnline();           // the version visitors last saw, while the node is offline
$history->entry($revision);       // the write that made a revision a version
$history->changes($from, $to);    // how the fields differ, keyed by field
$history->snapshot($revision);    // content, handle and paths of a revision
$history->complete();             // whether the events account for the publication

$cms->node->revision($id);        // a read-only node as a revision holds it
```

An entry is one write: the events that share a time and actor, with the revision they wrote or dropped; a revision without events, from before events were recorded, is an entry of its own. A version is a revision that was the main version, or the last state of a discarded draft; a draft's other saved states are entries but no versions. `versions()` leaves out the current main version and draft. `entries(changed: false)` leaves `changed` null and reads no revision, for a list or a count of the writes alone. `changes()` and `changed` compare as an editor tells values apart, with `History::HANDLE` and `History::PATHS` for handle and paths. Events begin with a database's history migration, so an older node may have only its creation: `complete()` is false then, and the history claims nothing about publications it did not see, `lastOnline()` included.

The panel words an entry's cause from its `source`: a restored version and a content migration in its own words, any other source by the message `{source}:history-cause` in that source's catalog, such as a plugin's, and by the source's name without one.

A content migration that changes the shape of stored content rewrites every revision, the main versions they materialize and the users' unsaved edits together, through the internal [Migration\Content](../src/Migration/Content.php) helper, which keeps the dates and records no event. Nodes are created through the store, which writes the revision, the publication row and the event a raw `INSERT` would miss.

#### Comparing states

`$history->changes($from, $to)` tells how two revisions of the node differ, and `$cms->node->diff($before, $after)` how any two states do, such as a revision and a user's unsaved edits; a state is an array of `content` and `settings`, the handle and paths. Both return a `History\Change` per field that differs, keyed by field, and check no permissions. The comparison resolves nothing: uids, stored option values and field names come back as stored, and titles, thumbnails and labels are the caller's. Pass `detail: false` to `changes()` for the field names alone, as `changed` lists them.

```php
foreach ($history->changes($entry->previous, $entry->revision) as $field => $change) {
    $change->kind;                  // Change::ADDED, REMOVED or CHANGED
    $change->type;                  // the field class as stored
    foreach ($change->locales as $locale => $detail) {
        // Diff\Values: before and after, such as a number or an option
        // Diff\Words: a text's segments, each EQUAL, REMOVED or ADDED
        // Diff\Document: rich text as parts, each a block UNCHANGED, ADDED,
        //   REMOVED, CHANGED (with word segments) or FORMATTED
        // Diff\Items: images, files, videos or references by uid
        // Diff\Rows: block and entry rows by uid, each with its own field changes
    }
    $change->meta;                  // the field's own values, such as a time zone
}
```

Only the locales that differ are listed, `zxx` when neutral. A text compares by its words: printed in order, the segments read as one text with its removed and added words. A text whose changed part runs to more than about 350 words on each side is not compared by word but replaced whole, and says so in `whole`. Rich text compares by block: lists and quotes are flattened into the blocks they hold, which name them in `context`, consecutive unchanged parts form a run to collapse, and the same words with other marks are formatted, not compared mark by mark; an inline image is a segment of its own with its asset uid. Items and rows are matched by uid: a kept one may have moved, a kept block may have a new `layout` on the grid, and both are told apart from a change of its content. A changed row's `fields` are compared as a node's content. A field class the comparison does not know, from a site, a plugin or no longer present, compares as the class it extends, else by the shape of its value: a list of rows or items by uid, anything else as values before and after. Stored data it cannot read shows as stored.

## Reading and editing texts

[Text\Texts](../src/Text/Texts.php) reads the texts of the nodes a finder query selects: text and textarea values and rich text paragraphs and headings, also inside block and entry rows, of the fields a node's type declares and whose `#[When]` conditions hold. Code and iframe fields are left out. Each [Text](../src/Text/Text.php) carries its node's title and path in its locale, and a JSON pointer to where its value is stored:

```php
foreach ($texts->of($cms->nodes->types('beer', 'news')->published(true)) as $text) {
    $text->id; $text->node; $text->type; $text->title; $text->path;
    $text->field; $text->locale; $text->pointer; $text->value;
}
```

Any finder query works: one node with `only($uid)`, a full-text search, a collection's entries. Nodes are read one at a time. `Text::id()` hashes node, field, locale, text and the text's occurrence among equal texts in its field, so an id that no longer resolves means the text changed or is gone.

`php run texts:export --out=texts.jsonl` writes the texts of all published nodes as JSON lines with the keys `id`, `node`, `type`, `title`, `path`, `field`, `locale`, `pointer` and `text`. `--type` selects type handles and `--exclude` leaves them out; both repeat. Translation, accessibility or tone checks and agents that work on a site's texts read this file.

[Text\Edits](../src/Text/Edits.php) opens a node's working copy to change its texts:

```php
$edit = $edits->open($uid);                         // null when the node is gone
$current = $edit->text($pointer);                   // null once the field or row is gone
$edit->replace($pointer, $start, $end, 'Golden');   // code points; keeps rich text marks
$edit->save($actor, cause: ['source' => 'acme-proofreader', 'check' => $id]);
```

`save()` stores the change where the panel saves an edit: into the draft of a published node of a type with drafts, else into the main version, and the history records the cause. An editor with unsaved edits of the node sees them as edits on an outdated state, as after another editor's save. Open the node again after a save to change it further. Neither service checks permissions; each caller checks them for its user, a panel route with `#[Permission]`, an API endpoint or a console command for whoever runs it.

## Menus

`$cms->menu('main')` returns an iterable [Finder\Menu](../src/Finder/Menu.php); `html($class, $tag)` returns the escaped nested markup as `Cosray\Markup`. An existing empty menu renders nothing; an unknown handle raises an error.

Items link to nodes (`node`), literal localized URLs (`url`), or catalog assets (`asset`); other types render as labels. Node links follow the node's current localized path and inherit its title unless overridden. The `children` type expands published, visible children dynamically, with node queries per configured item and depth, ordered by title, creation, last change, or the parent's manual order. Hidden parents remove their subtree from ordinary output. Locale maps follow configured fallbacks and neutral `zxx` values.

[Cosray\Menus](../src/Menus.php) is the write API. It enforces same-menu parents, rejects cycles, supports subtree removal, and synchronizes reference indexes. `place()` uses an exact sibling index; `move()` uses loose sort positions. Menu depth limits constrain authoring rather than rendering. Writes accept an optional `Cosray\Actor`, defaulting to the system user. The panel area needs `edit-menus`; creating, deleting, or renaming a menu additionally needs `manage-menus`.
