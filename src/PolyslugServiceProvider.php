<?php

declare(strict_types=1);

namespace Polyslug;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Laravel\Head\HeadManager;
use Override;
use Polyslug\Console\BackfillSlugsCommand;
use Polyslug\Console\DoctorCommand;
use Polyslug\Console\ForgetOrphansCommand;
use Polyslug\Console\MakePolyslugCommand;
use Polyslug\Console\SitemapCommand;
use Polyslug\Contracts\IdentityEncoder;
use Polyslug\Contracts\Sluggable;
use Polyslug\Contracts\SlugGenerator;
use Polyslug\Contracts\TokenScheme;
use Polyslug\Encoders\RandomTokenEncoder;
use Polyslug\Encoders\SequentialTokenEncoder;
use Polyslug\Encoders\SqidsEncoder;
use Polyslug\Generators\DefaultSlugGenerator;
use Polyslug\Http\Middleware\EnsureCanonicalSlug;
use Polyslug\Support\ConfigChoice;
use Polyslug\Support\PolyslugHead;
use Polyslug\Support\PolyslugOpenGraphLocales;
use Polyslug\Support\RandomTokenScheme;
use Polyslug\Support\SequentialTokenScheme;
use Polyslug\Support\TokenAlphabet;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PolyslugServiceProvider extends ServiceProvider
{
    /**
     * The sections of the config that are catalogs, as dotted paths from the config key: maps whose
     * keys the host chooses, one entry per plan, per document or per signing key. A key that a
     * published catalog leaves out was removed by the host rather than added by a later release, so
     * the merge takes a published catalog as it stands. A catalog the host never published arrives
     * whole from the default. A package lists such a section here, for example
     * 'polyslug.plans'.
     *
     * @var list<string>
     */
    private const array CATALOG_SECTIONS = [];

    /**
     * Whether the bundled migrations are registered automatically. Disable with
     * self::ignoreMigrations() to publish and manage them in the host app instead.
     */
    public static bool $runsMigrations = true;

    /**
     * The random short-link width when `polyslug.short_links.length` says nothing.
     *
     * Ten rather than the identity token's sixteen, because a short link is meant to be typed
     * off a page and read out loud — and it is not the thing a record is resolved by, so it
     * carries less. It lives here rather than on RandomTokenScheme because it is a property of
     * this feature, not of the scheme, which serves both stores.
     */
    public const int SHORT_LINK_LENGTH = 10;

    public static function ignoreMigrations(): void
    {
        self::$runsMigrations = false;
    }

    #[Override]
    public function register(): void
    {
        $this->mergeConfigRecursivelyFrom(__DIR__.'/../config/polyslug.php', 'polyslug');

        // Scoped like the stored-token encoders below, because it hands one of them out: a
        // singleton here would keep the first request's or job's instance, memo and all.
        $this->app->scoped(IdentityEncoder::class, static function (Application $app): IdentityEncoder {
            // The fallback matters as much as the config file: mergeConfigFrom covers a
            // consumer who never published the config, but a config published from an older
            // version has no 'encoder' key at all and lands here. Both paths must arrive at
            // the leak-free encoder, or "safe by default" holds only for new installs.
            $encoder = $app->make(ConfigRepository::class)->get('polyslug.encoder', RandomTokenEncoder::class);
            $instance = is_string($encoder) ? $app->make($encoder) : null;

            if (! $instance instanceof IdentityEncoder) {
                throw new InvalidArgumentException(sprintf(
                    'The [polyslug.encoder] config must be a class-string implementing %s.',
                    IdentityEncoder::class,
                ));
            }

            return $instance;
        });

        // Shared, unlike the Sqids binding below, and the difference is state rather than
        // style: a stored-token encoder memoizes what it has read, so a rendered list costs one
        // query instead of one per row. Resolved per call it would hand back an empty memo
        // every time, and polyslugPreload() — which groups models by the object identity of
        // their encoder — would fill a memo that is discarded before the first route key is
        // built. That is what a model naming one of these explicitly through
        // `#[Polyslug(encoder: …)]` used to get: the class was bound nowhere, so the
        // container built a fresh instance for every resolution, while the default path
        // (through the IdentityEncoder binding) kept exactly one.
        //
        // Scoped rather than singletons, because the memo describes the database at the moment
        // it was read, misses included. Laravel drops scoped instances after every request under
        // Octane and after every job a queue worker runs. A singleton outlived both, so a worker
        // kept answering from its first job's memo: a token that was not issued yet when that
        // job looked stayed unknown in every job after it.
        $this->app->scoped(RandomTokenEncoder::class, static function (Application $app): RandomTokenEncoder {
            $options = self::tokenOptions($app, 'polyslug.random_token');

            return new RandomTokenEncoder($options['length'] ?? RandomTokenEncoder::DEFAULT_LENGTH, $options['alphabet']);
        });

        $this->app->scoped(SequentialTokenEncoder::class, static function (Application $app): SequentialTokenEncoder {
            $options = self::tokenOptions($app, 'polyslug.sequential_token');

            return new SequentialTokenEncoder($options['length'] ?? SequentialTokenEncoder::DEFAULT_LENGTH, $options['alphabet']);
        });

        // The scheme the /go/{token} short link draws from — its own token space, and its
        // own setting, because a printed or spoken link wants a different trade from the
        // token inside every URL. Bound rather than built inline so a consumer can replace
        // it wholesale with a scheme of their own.
        $this->app->singleton(TokenScheme::class, static function (Application $app): TokenScheme {
            $options = self::tokenOptions($app, 'polyslug.short_links');
            $scheme = ConfigChoice::read('short_links.scheme', ['random', 'sequential'], 'random');

            // The default length is the scheme's, not the section's, and that is not a detail.
            // One setting serves both schemes here, and the sensible starting width differs by
            // an order of magnitude: ten random characters is a short link, ten counted ones
            // is `0000000000` for the first record. A section-level default would hand that to
            // anyone who switched the scheme and did not also think to change the length.
            return $scheme === 'sequential'
                ? new SequentialTokenScheme($options['length'] ?? SequentialTokenScheme::DEFAULT_LENGTH, $options['alphabet'])
                : new RandomTokenScheme($options['length'] ?? self::SHORT_LINK_LENGTH, $options['alphabet']);
        });

        $this->app->bind(SqidsEncoder::class, static function (Application $app): SqidsEncoder {
            $config = $app->make(ConfigRepository::class);
            $alphabet = $config->get('polyslug.sqids.alphabet');
            $minLength = $config->get('polyslug.sqids.min_length', 0);

            return new SqidsEncoder(
                is_string($alphabet) ? $alphabet : null,
                is_int($minLength) ? $minLength : 0,
            );
        });

        $this->app->bind(SlugGenerator::class, DefaultSlugGenerator::class);
    }

    /**
     * The length and alphabet under a token-settings config key, defaulted rather than
     * demanded.
     *
     * A published config file from an older version has none of these keys at all, so every
     * read has to survive their absence — the same reason the encoder binding above carries
     * its own fallback. A malformed value takes the default here instead of being coerced;
     * the schemes then validate what they are actually handed, so a bad alphabet is refused
     * by the one place that knows what makes an alphabet legal.
     *
     * @return array{length: int|null, alphabet: TokenAlphabet|null}
     */
    private static function tokenOptions(Application $app, string $key): array
    {
        $config = $app->make(ConfigRepository::class);
        $length = $config->get($key.'.length');
        $alphabet = $config->get($key.'.alphabet');

        return [
            'length' => is_int($length) ? $length : null,
            'alphabet' => is_string($alphabet) ? new TokenAlphabet($alphabet) : null,
        ];
    }

    public function boot(): void
    {
        // No views, no translations and no routes. This package renders nothing and
        // emits no user-facing text (its exception messages and console output address
        // developers), and it deliberately registers no route of its own: the one
        // controller it ships, ShortLinkController, is mounted by the consuming
        // application at a path of its choosing — its docblock and the Sluggable
        // contract both say so. A routes file with nothing in it is scaffolding that
        // costs a require on every boot and documents a route that does not exist.

        if (self::$runsMigrations) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('polyslug.canonical', EnsureCanonicalSlug::class);
        // An explicit binding receives the value and the route and nothing else, so what the
        // route declares for this parameter, a binding field and ->withTrashed(), is read here
        // and handed on, where implicit binding would have applied it on its own.
        $router->bind('polyslug', function (string $value, Route $route): Model {
            $type = $route->parameter('type');

            return Container::getInstance()->make(PolyslugResolver::class)->resolve(
                is_string($type) ? $type : '',
                $value,
                $route->bindingFieldFor('polyslug'),
                $route->allowsTrashedBindings(),
            ) ?? throw new NotFoundHttpException;
        });

        // Route::polyslug('/pages/{page}', ...) wires SubstituteBindings then polyslug.canonical
        // in the correct order, so self-heal can never silently no-op from a mis-ordered stack.
        //
        // $action is Closure|array|string|null rather than `callable`, which is what this
        // said before and was wider than the framework. The one callable shape that is
        // none of those three — an invokable object — does not reach a controller: it
        // fatals inside Router::createRoute with "Cannot use object of type ... as array"
        // at registration time. Advertising it was an invitation to a fatal, and it is
        // also the type RouteRegistrar declares for its own get(), so both chain
        // positions now say the same thing.
        $router->macro('polyslug', fn (string $uri, array|string|Closure|null $action = null): Route => $router->get($uri, $action)->middleware([SubstituteBindings::class, 'polyslug.canonical']));

        // And on the registrar, because Macroable declares $macros inside the trait: Router
        // and RouteRegistrar keep separate bags, so registering on one leaves the other
        // throwing BadMethodCallException. RouteRegistrar is what every chained form lands
        // on — Route::middleware(...)->polyslug(...), Route::prefix(...)->polyslug(...) —
        // and that is the shape a consumer reaches for the moment the route needs auth or a
        // prefix. `get` is a passthru verb there and returns the Route, so the body is the
        // same one line and the group's own attributes are preserved.
        RouteRegistrar::macro('polyslug', function (string $uri, array|string|Closure|null $action = null): Route {
            /** @var RouteRegistrar $this */
            return $this->get($uri, $action)->middleware([SubstituteBindings::class, 'polyslug.canonical']);
        });

        Blade::directive(
            'polyslugHreflang',
            static fn (string $expression): string => "<?php echo \\Polyslug\\Support\\PolyslugBlade::hreflang({$expression}); ?>",
        );

        $this->registerHeadIntegration();

        if ($this->app->runningInConsole()) {
            $this->commands([BackfillSlugsCommand::class, DoctorCommand::class, ForgetOrphansCommand::class, MakePolyslugCommand::class, SitemapCommand::class]);
            $this->registerPublishing();
        }
    }

    /**
     * laravel/head is an optional companion, never a dependency. When the host has it,
     * a Polyslug model can describe the four <head> facts Polyslug alone knows:
     *
     *     Head::polyslug($page);   // canonical + hreflang + og:locale + indexability
     *
     * Everything below is skipped without it, PolyslugHead is then never loaded, and
     * the package behaves exactly as it did before. That is why the class reference is
     * guarded rather than merely imported — an import that only resolves because the class
     * happens to sit in the vendor tree is a fatal waiting for the first install that does
     * not carry it.
     */
    private function registerHeadIntegration(): void
    {
        // laravel/head is optional: without it nothing below runs, and PolyslugHead is never
        // loaded.
        if (class_exists(HeadManager::class)) {
            HeadManager::macro('polyslug', function (Sluggable $model, ?string $locale = null): HeadManager {
                /** @var HeadManager $this */
                return PolyslugHead::apply($this, $model, $locale);
            });

            // og:locale:alternate is the one Open Graph property a multilingual page
            // repeats, and laravel/head's meta() cannot repeat a key — it stores tags in
            // an array keyed by attribute|key|media, so the second call overwrites the
            // first. TagRegistry::extend() is the sanctioned answer, and the only one:
            // both render paths iterate the registry, so a builder that is not registered
            // is never rendered no matter what data it holds.
            //
            // callAfterResolving, not make(): laravel/head may register after this
            // provider boots, and forcing HeadManager into existence here would resolve a
            // singleton the request may never use. It also covers the opposite order —
            // the callback fires immediately when the manager is already resolved. The
            // registration is idempotent on laravel/head's side.
            $this->callAfterResolving(
                HeadManager::class,
                static fn (HeadManager $head): HeadManager => $head->extend(PolyslugOpenGraphLocales::class),
            );
        }
    }

    private function registerPublishing(): void
    {
        // Resolve publish targets through the Application contract's path methods
        // (available via illuminate/contracts), not the config_path()/database_path()/
        // resource_path()/lang_path() global helpers. Those are Foundation helpers,
        // shipped only with laravel/framework — which this package does not require —
        // so the helper form would freeze a wrong dependency contract and fatal in a
        // non-Foundation host. The method form is behavior-identical.
        //
        // Each group carries the bare 'polyslug' umbrella tag on top of its specific
        // one, so `vendor:publish --tag="polyslug"` publishes every resource at once —
        // the tag convention Laravel's official package skeleton establishes.
        $this->publishes([
            __DIR__.'/../config/polyslug.php' => $this->app->configPath('polyslug.php'),
        ], ['polyslug', 'polyslug-config']);

        // publishesMigrations(), not publishes(): when the application has
        // `database.migrations.update_date_on_publish` on, as Laravel's default
        // configuration ships it, the bundled 0001_01_01_000000 ordering prefix is
        // rewritten to the publish date, so a published migration sorts after the
        // application's existing migrations. With the option off the files keep their
        // prefix. Either order is safe: the migrations create and change only the
        // package's own polyslug_* tables.
        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
        ], ['polyslug', 'polyslug-migrations']);

        // There is deliberately no views or lang group: the package ships neither.
        // Both existed until 0.4.0 and contained only the generator's placeholders
        // ("This is an example Polyslug translation string."), so publishing them
        // copied scaffolding into consuming applications.
    }

    /**
     * Lay the shipped defaults under a published config file, all the way down.
     *
     * Not `mergeConfigFrom()`, and the difference only shows up months later. Laravel's
     * own merge is a single `array_merge` at the top level, so it asks one question per
     * top-level key: is it there? A host that published the config file has every top-level
     * key, which means a key added inside one of those blocks by a later release never
     * arrives. The block the host published wins whole.
     *
     * The failure is silent in both directions that matter. Nothing errors, nothing logs —
     * the new setting reads as `null` (or as `[]`), so a feature added in a minor
     * release is off for exactly the hosts that had customized that area, and a corrected
     * security default never takes effect. Measured on a real upgrade: a routing flag added
     * one minor after a host published its config stayed `null` for eleven releases.
     *
     * Note: recursing is not enough on its own — a list is a value, never a structure.
     * `array_merge_recursive()` concatenates lists and `array_replace_recursive()` merges
     * them by index. Measured, not recalled — a host narrowing a shipped `['web', 'api']`
     * to `['admin']` gets back `['web', 'api', 'admin']` from the first and
     * `['admin', 'api']` from the second. Both hand back an entry the host deliberately
     * removed, and on an allowlist that is a security regression rather than a merge. So
     * recursion stops at any list on either side and the published value replaces the shipped one
     * whole.
     *
     * `array_is_list([])` is true, which is the behavior you want here: an empty array is a
     * host saying "none", and descending into it could only re-introduce what it emptied.
     *
     * Recursion stops at a catalog as well, a section named in CATALOG_SECTIONS. Its keys are the
     * host's, so a key missing from the published catalog is one the host removed, and laying the
     * default under it would hand that entry back.
     *
     * A host with a cached config is not merged at runtime: the cache already holds the merge
     * `config:cache` did when it ran. A key a later release adds is missing from it until the host
     * caches again, so a package that reads a nested key needs its read-site fallback to agree with
     * the shipped default.
     */
    private function mergeConfigRecursivelyFrom(string $path, string $key): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $shipped = require $path;

        $repository = $this->app->make(ConfigRepository::class);
        $existing = $repository->get($key);

        // Both sides come off disk or out of the container, so neither is provably
        // string-keyed here — a config array is just an array. The recursion below is
        // written for exactly that: it asks whether a value is a list, never whether a key
        // is a string.
        $repository->set($key, $this->mergeConfigSections(
            is_array($shipped) ? $shipped : [],
            is_array($existing) ? $existing : [],
            $key.'.',
            self::CATALOG_SECTIONS,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $shipped
     * @param  array<array-key, mixed>  $published
     * @param  string  $path  the dotted path of the two maps, so a catalog is recognized at any depth
     * @param  list<string>  $catalogs  the dotted paths of the catalogs, which the merge takes as published
     * @return array<array-key, mixed>
     */
    private function mergeConfigSections(array $shipped, array $published, string $path = '', array $catalogs = []): array
    {
        foreach ($shipped as $key => $value) {
            if (! array_key_exists($key, $published)) {
                $published[$key] = $value;

                continue;
            }

            // Recurse only where both sides are maps and the section is no catalog. If either is a
            // list, or the published value is a scalar or an explicit null, what the host wrote
            // stands. An explicit null is a value like any other here, which keeps "write => null
            // to switch this off" working exactly as a shipped config file describes it.
            if (is_array($value) && is_array($published[$key]) && ! array_is_list($value) && ! array_is_list($published[$key]) && ! in_array($path.$key, $catalogs, true)) {
                $published[$key] = $this->mergeConfigSections($value, $published[$key], $path.$key.'.', $catalogs);
            }
        }

        return $published;
    }
}
