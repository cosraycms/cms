<?php

declare(strict_types=1);

namespace Cosray\Config;

/**
 * @phpstan-type SessionOptions = array{
 *     cookie_httponly: bool,
 *     cookie_samesite: string,
 *     cookie_secure: bool,
 *     cookie_lifetime: int,
 *     gc_maxlifetime: int,
 *     cache_expire: int,
 *     ...<string, mixed>
 * }
 *
 * @phpstan-type MimeMap = array<string, non-empty-list<string>>
 * @phpstan-type DbPlaceholders = array<non-empty-string, array<non-empty-string, string>>
 *
 * @phpstan-type BuiltinConfig = array{
 *     'app.name': string,
 *     'app.title': ?string,
 *     'app.debug': bool,
 *     'app.env': string,
 *     'app.disallow_robots': bool,
 *     'app.secret': ?string,
 *     'app.timezone': string,
 *     'app.url_prefix': string,
 *     'app.url': ?string,
 *     'app.trusted_proxies': string|list<string>,
 *
 *     'plugins': list<class-string<\Cosray\Plugin\Plugin>|\Cosray\Plugin\Plugin>,
 *     'webhooks': list<array{url: string, secret?: ?string, events?: list<string>}>,
 *
 *     'auth.remember_lifetime': int,
 *
 *     'path.root': string,
 *     'path.public': string,
 *     'path.assets': string,
 *     'path.cache': string,
 *     'path.views': string,
 *
 *     'panel.path': string,
 *     'panel.theme': null|string|list<string>,
 *     'panel.logo': ?string,
 *     'panel.dashboard': bool,
 *     'panel.all_content': bool,
 *     'panel.locale': ?string,
 *     'panel.region': ?string,
 *     'panel.embed': list<string>,
 *
 *     'api.path': ?string,
 *     'api.anonymous': bool,
 *     'api.origins': list<string>,
 *     'api.max_age': int,
 *     'api.preview': ?string,
 *
 *     'error.enabled': bool,
 *     'error.renderer': null|class-string<\Celema\Core\Error\Renderer>|\Celema\Core\Error\Renderer,
 *     'error.trusted': list<class-string>,
 *     'error.views': null|string|list<string>,
 *     'error.whoops': bool,
 *
 *     'icons.local.paths': string|list<string>,
 *     'icons.iconify.base_url': string,
 *     'icons.iconify.timeout': int,
 *     'icons.iconify.user_agent': string,
 *
 *     'db.dsn': ?string,
 *     'db.sql': string|list<string>,
 *     'db.migrations': string|list<string>,
 *     'db.placeholders': DbPlaceholders,
 *     'db.print': bool,
 *     'db.options': array<int, mixed>,
 *     'db.reuse': bool,
 *     'db.slow': null|int|float,
 *
 *     'session.enabled': bool,
 *     'session.options': SessionOptions,
 *     'session.handler': ?\SessionHandlerInterface,
 *
 *     'media.backend': string,
 *     'media.fileserver': null|'apache'|'nginx',
 *
 *     'upload.mimetypes.file': MimeMap,
 *     'upload.mimetypes.image': MimeMap,
 *     'upload.mimetypes.video': MimeMap,
 *     'upload.maxsize': int,
 *     'upload.maxsize.video': int,
 *
 *     'uid.alphabet': non-empty-string,
 *     'uid.length': positive-int,
 *
 *     'password.breach_check': bool,
 *
 *     'queue.after_response': bool,
 *
 *     'mail.transports': array<string, string>,
 *     'mail.factories': list<class-string>,
 *     'mail.from': ?string,
 *     'mail.redirect': string|list<string>,
 *     'mail.views': string|list<string>,
 *
 *     'maintenance.file': string,
 *     'maintenance.allow': list<string>,
 *     'seo.title': string,
 *     'seo.image': ?string,
 *
 *     'log.file': string,
 *     'log.level': string
 * }
 *
 * @phpstan-type BuiltinConfigInput = array{
 *     'app.name'?: string,
 *     'app.title'?: ?string,
 *     'app.debug'?: bool,
 *     'app.env'?: string,
 *     'app.disallow_robots'?: bool,
 *     'app.secret'?: null|string,
 *     'app.timezone'?: string,
 *     'app.url_prefix'?: string,
 *     'app.url'?: ?string,
 *     'app.trusted_proxies'?: string|list<string>,
 *
 *     'plugins'?: list<class-string<\Cosray\Plugin\Plugin>|\Cosray\Plugin\Plugin>,
 *     'auth.remember_lifetime'?: int,
 *     'path.root'?: string,
 *     'path.public'?: string,
 *     'path.assets'?: string,
 *     'path.cache'?: string,
 *     'path.views'?: string,
 *     'panel.path'?: string,
 *     'panel.theme'?: null|string|list<string>,
 *     'panel.logo'?: null|string,
 *     'panel.dashboard'?: bool,
 *     'panel.all_content'?: bool,
 *     'panel.locale'?: null|string,
 *     'panel.region'?: null|string,
 *     'error.enabled'?: bool,
 *     'error.renderer'?: mixed,
 *     'error.trusted'?: list<class-string>,
 *     'error.views'?: null|string|list<string>,
 *     'error.whoops'?: bool,
 *     'icons.local.paths'?: string|list<string>,
 *     'icons.iconify.base_url'?: string,
 *     'icons.iconify.timeout'?: int,
 *     'icons.iconify.user_agent'?: string,
 *     'db.dsn'?: null|string,
 *     'db.sql'?: string|list<string>,
 *     'db.migrations'?: string|list<string>,
 *     'db.placeholders'?: DbPlaceholders,
 *     'db.print'?: bool,
 *     'db.options'?: array<int, mixed>,
 *     'db.slow'?: null|int|float,
 *     'session.enabled'?: bool,
 *     'session.options'?: array<string, mixed>,
 *     'session.handler'?: ?\SessionHandlerInterface,
 *     'media.backend'?: string,
 *     'media.fileserver'?: null|'apache'|'nginx',
 *     'upload.mimetypes.file'?: MimeMap,
 *     'upload.mimetypes.image'?: MimeMap,
 *     'upload.mimetypes.video'?: MimeMap,
 *     'upload.maxsize'?: int,
 *     'upload.maxsize.video'?: int,
 *     'uid.alphabet'?: non-empty-string,
 *     'uid.length'?: positive-int,
 *     'password.breach_check'?: bool,
 *     'queue.after_response'?: bool,
 *     'mail.transports'?: array<string, string>,
 *     'mail.factories'?: list<class-string>,
 *     'mail.from'?: ?string,
 *     'mail.redirect'?: string|list<string>,
 *     'mail.views'?: string|list<string>,
 *     'maintenance.file'?: string,
 *     'maintenance.allow'?: list<string>,
 *     'seo.title'?: string,
 *     'seo.image'?: ?string,
 *     'log.file'?: string,
 *     'log.level'?: string
 * }
 */
final class Types {}
