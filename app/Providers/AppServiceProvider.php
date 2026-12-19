<?php

namespace App\Providers;

use App\Blocks\BlockRegistry;
use App\Blocks\BlockType;
use App\Blocks\Types\AnnouncementBlock;
use App\Blocks\Types\AuthorBlock;
use App\Blocks\Types\BreadcrumbsBlock;
use App\Blocks\Types\CalloutBlock;
use App\Blocks\Types\CallToActionBlock;
use App\Blocks\Types\CollectionListBlock;
use App\Blocks\Types\ContactDetailsBlock;
use App\Blocks\Types\EntryFieldsBlock;
use App\Blocks\Types\FaqBlock;
use App\Blocks\Types\FeatureGridBlock;
use App\Blocks\Types\FilesBlock;
use App\Blocks\Types\FormBlock;
use App\Blocks\Types\GalleryBlock;
use App\Blocks\Types\HeroBlock;
use App\Blocks\Types\ImageBlock;
use App\Blocks\Types\ImageTextBlock;
use App\Blocks\Types\LogosBlock;
use App\Blocks\Types\OpeningHoursBlock;
use App\Blocks\Types\PortfolioBlock;
use App\Blocks\Types\PostListBlock;
use App\Blocks\Types\PricingTableBlock;
use App\Blocks\Types\RecordChartBlock;
use App\Blocks\Types\RecordDetailBlock;
use App\Blocks\Types\RecordFormBlock;
use App\Blocks\Types\RecordListBlock;
use App\Blocks\Types\RecordNumbersBlock;
use App\Blocks\Types\ReusableSectionBlock;
use App\Blocks\Types\RichTextBlock;
use App\Blocks\Types\SectionBlock;
use App\Blocks\Types\ServicesBlock;
use App\Blocks\Types\SocialLinksBlock;
use App\Blocks\Types\SpacerBlock;
use App\Blocks\Types\StatsBlock;
use App\Blocks\Types\TableOfContentsBlock;
use App\Blocks\Types\TeamBlock;
use App\Blocks\Types\TestimonialsBlock;
use App\Blocks\Types\VideoBlock;
use App\Extensions\Entitlements;
use App\Extensions\UnlimitedEntitlements;
use App\Mail\Transport\CloudflareTransport;
use App\Models\AppRecord;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Media;
use App\Models\Page;
use App\Models\Post;
use App\Models\Redirect;
use App\Models\ReusableSection;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\User;
use App\Observers\RecordAccountChanges;
use App\Services\Apps\AccessRules;
use App\Services\Automations\Outbox;
use App\Services\Design\CustomCss;
use App\Services\Design\SiteDesignService;
use App\Services\Search\DatabaseSearch;
use App\Services\Search\SearchEngine;
use App\Services\Search\SearchIndex;
use App\Services\Website\PublicCache;
use App\Support\Ssr\MonitoredSsrGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Inertia\Ssr\Gateway;

/**
 * Class AppServiceProvider.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Core block types. Each one needs a matching component in
     * resources/js/website/blocks/registry.ts (checked by BlockRegistryParityTest).
     *
     * @var list<class-string<BlockType>>
     */
    public const BLOCK_TYPES = [
        HeroBlock::class,
        RichTextBlock::class,
        ImageBlock::class,
        SectionBlock::class,
        GalleryBlock::class,
        ImageTextBlock::class,
        FeatureGridBlock::class,
        CallToActionBlock::class,
        FaqBlock::class,
        TestimonialsBlock::class,
        VideoBlock::class,
        SpacerBlock::class,
        FilesBlock::class,
        ServicesBlock::class,
        TeamBlock::class,
        LogosBlock::class,
        StatsBlock::class,
        PortfolioBlock::class,
        ContactDetailsBlock::class,
        OpeningHoursBlock::class,
        SocialLinksBlock::class,
        AnnouncementBlock::class,
        PostListBlock::class,
        AuthorBlock::class,
        TableOfContentsBlock::class,
        FormBlock::class,
        PricingTableBlock::class,
        ReusableSectionBlock::class,
        CalloutBlock::class,
        CollectionListBlock::class,
        EntryFieldsBlock::class,
        BreadcrumbsBlock::class,
        RecordFormBlock::class,
        RecordListBlock::class,
        RecordDetailBlock::class,
        RecordNumbersBlock::class,
        RecordChartBlock::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Public site search. Bind another SearchEngine to use a search service.
        $this->app->bindIf(SearchEngine::class, DatabaseSearch::class);

        // What the plan includes. A hosting or commercial package binds its own.
        $this->app->singletonIf(Entitlements::class, UnlimitedEntitlements::class);

        $this->app->singleton(BlockRegistry::class, function ($app) {
            $registry = new BlockRegistry;

            foreach (self::BLOCK_TYPES as $type) {
                $registry->register($app->make($type));
            }

            return $registry;
        });

        $this->app->singleton(Gateway::class, MonitoredSsrGateway::class);

        // Knows which automation is at work, for as long as a request or job lasts.
        $this->app->scoped(Outbox::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        User::observe(RecordAccountChanges::class);

        Mail::extend('cloudflare', fn () => new CloudflareTransport(
            (string) config('services.cloudflare_email.account_id'),
            (string) config('services.cloudflare_email.token'),
        ));

        // The published website theme styles every page (website, sign-in
        // pages and member area); public pages also get its header and footer.
        View::composer('app', fn ($view) => $view->with([
            'themeCss' => app(SiteDesignService::class)->css(),
            ...$this->customCss(),
        ]));

        // Public website data (sitemap, feed, sections) is rebuilt when what it shows changes.
        foreach ([Setting::class, Category::class, Tag::class, Redirect::class, Media::class] as $model) {
            $model::saved(fn () => app(PublicCache::class)->flush());
            $model::deleted(fn () => app(PublicCache::class)->flush());
        }

        // Search shows category and tag names, so renaming one updates its posts.
        foreach ([Category::class, Tag::class] as $model) {
            $model::saved(function (Category|Tag $term): void {
                if ($term->wasChanged('name')) {
                    $term->posts()->lazyById(200)->each(fn (Post $post) => app(SearchIndex::class)->sync($post));
                }
            });
        }

        // Stable type names for polymorphic columns (content versions, audit log).
        Relation::morphMap([
            Page::contentType() => Page::class,
            Post::contentType() => Post::class,
            Entry::contentType() => Entry::class,
            ReusableSection::MORPH => ReusableSection::class,
            AppRecord::TYPE => AppRecord::class,
        ]);

        // Website forms: a few tries a minute per visitor and form, and a cap per hour.
        RateLimiter::for('form-submissions', fn (Request $request) => [
            Limit::perMinute(5)->by('form:'.$request->route('form').'|'.$request->ip()),
            Limit::perHour(30)->by('forms:'.$request->ip()),
        ]);

        // Unlocking password-protected content: a few tries per minute for
        // each visitor and item, so passwords cannot be guessed quickly.
        RateLimiter::for('comments', fn (Request $request) => [
            Limit::perMinute(5)->by('comment:'.($request->user()?->getKey() ?? $request->ip())),
            Limit::perHour(40)->by('comments:'.$request->ip()),
        ]);

        // Members saving, moving and deleting in the website's app. Guests get less.
        RateLimiter::for('app-writes', fn (Request $request) => ! app(AccessRules::class)->isGuest($request->user())
            ? Limit::perMinute(40)->by('app:'.$request->user()->getKey())
            : [Limit::perMinute(5)->by('app:'.$request->ip()), Limit::perHour(30)->by('apps:'.$request->ip())]);

        RateLimiter::for('content-password', fn (Request $request) => Limit::perMinute(5)
            ->by($request->ip().'|'.$request->route('type').'|'.$request->route('id')));
    }

    /**
     * Custom CSS that fetches anything could send out what a page holds or
     * what is typed there. Every page gets it without those parts; the whole
     * of it is sent switched off, for resources/js/lib/custom-css.ts to turn
     * on where there is nothing to read.
     *
     * @return array{customCss: string, customCssFull: string|null}
     */
    private function customCss(): array
    {
        $css = app(SiteDesignService::class)->customCss('website');
        $safe = CustomCss::withoutRequests($css);

        return ['customCss' => $safe, 'customCssFull' => $safe === $css ? null : $css];
    }
}
