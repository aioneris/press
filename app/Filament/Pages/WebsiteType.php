<?php

namespace App\Filament\Pages;

use App\Filament\AdminGroups;
use App\Models\Setting;
use App\Models\User;
use App\Templates\StarterHomepage;
use App\Templates\StarterTemplate;
use App\Templates\StarterTemplates;
use App\Templates\TemplateInstaller;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * What the website is for (a starter template), changeable after setup.
 * Switching adds that type's pages and design, after a warning.
 */
class WebsiteType extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::PUBLISH;

    /** Shown under Design in the menu, only while Design or this page is open. */
    protected static ?string $navigationParentItem = 'Design';

    protected static ?int $navigationSort = 100;

    protected static ?string $slug = 'website-type';

    protected static ?string $title = 'Website type';

    protected string $view = 'filament.pages.website-type';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && Gate::forUser($user)->allows('modify', Setting::class);
    }

    public function getSubheading(): string
    {
        return 'What the site is for: the sample pages and design it starts with.';
    }

    /**
     * @return list<array{key: string, name: string, description: string, icon: string, current: bool}>
     */
    public function siteTypeCards(): array
    {
        $current = Setting::getValue(TemplateInstaller::SITE_TYPE);
        $templates = app(StarterTemplates::class)->all();
        // The plain starter first, then the full websites.
        uksort($templates, fn (string $a, string $b) => ($a === 'starter' ? 0 : 1) <=> ($b === 'starter' ? 0 : 1));

        return array_values(array_map(fn (StarterTemplate $template) => [
            'key' => $template->key(),
            'name' => $template->name(),
            'description' => $template->description(),
            'icon' => $template->icon(),
            'current' => $current === $template->key(),
        ], $templates));
    }

    /**
     * Opened from a website type card, with the template's key as an argument.
     */
    public function changeSiteTypeAction(): Action
    {
        return Action::make('changeSiteType')
            ->authorize(fn () => static::canAccess())
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('warning')
            ->modalWidth('lg')
            ->modalHeading(fn (array $arguments) => 'Switch to '.($this->siteType($arguments)?->name() ?? 'this type').'?')
            ->modalDescription(fn (array $arguments) => $this->siteTypeWarning($this->siteType($arguments)))
            ->schema([
                Checkbox::make('understood')
                    ->label('I understand this changes the live website straight away')
                    ->accepted()
                    ->validationMessages(['accepted' => 'Tick the box to confirm.']),
            ])
            ->modalSubmitActionLabel('Switch website type')
            ->color('warning')
            ->action(function (array $arguments): void {
                $template = $this->siteType($arguments);

                if ($template === null) {
                    Notification::make()->title('That website type no longer exists')->warning()->send();

                    return;
                }

                /** @var User $actor */
                $actor = Auth::user();

                // An untouched starter homepage makes way, so the new home page gets its address.
                if ($template->key() !== 'starter') {
                    app(StarterHomepage::class)->removeIfUntouched($actor);
                }

                $result = app(TemplateInstaller::class)->install($actor, $template, [
                    'conflicts' => TemplateInstaller::RENAME,
                    'design' => true,
                    'homepage' => true,
                    'publish' => true,
                ]);

                Notification::make()
                    ->title('The website is now a '.$template->name())
                    ->body(trans_choice('{0} No new pages|{1} 1 new page|[2,*] :count new pages', $result['pages']).' and '.trans_choice('{0}no new posts|{1}1 new post|[2,*]:count new posts', $result['posts']).' were added. Edit them under Write and Publish.')
                    ->success()
                    ->send();
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function siteType(array $arguments): ?StarterTemplate
    {
        return app(StarterTemplates::class)->get(is_string($arguments['template'] ?? null) ? $arguments['template'] : null);
    }

    private function siteTypeWarning(?StarterTemplate $template): HtmlString
    {
        if ($template === null) {
            return new HtmlString('');
        }

        $plan = app(TemplateInstaller::class)->plan($template);
        $replacesStarter = $template->key() !== 'starter' && app(StarterHomepage::class)->untouched() !== null;
        // The untouched starter homepage is removed first, so its address is free again.
        $conflicts = array_values(array_filter($plan['conflicts'], fn (array $conflict) => ! ($replacesStarter && $conflict['slug'] === 'home')));
        $items = array_filter([
            'Adds '.trans_choice('{1} 1 sample page|[2,*] :count sample pages', max(1, $plan['pages'])).($plan['posts'] > 0 ? ' and '.trans_choice('{1}1 blog post|[2,*]:count blog posts', $plan['posts']) : '').', published straight away.',
            $conflicts !== [] ? trans_choice('{1}One of them uses an address you already have, so it gets a new one (/:slug-2).|[2,*]:count of them use addresses you already have, so they get new ones (such as /:slug-2).', count($conflicts), ['slug' => e($conflicts[0]['slug'])]) : null,
            'Replaces the header, footer, menus and theme with the '.e($template->name()).' ones. The current design stays in Design history, and your custom CSS is kept.',
            'Makes its home page the website\'s homepage.',
            $replacesStarter ? 'Removes the starter homepage, which has not been edited.' : null,
            'Keeps everything you made: your existing pages, posts and uploads are not deleted.',
            'Unpublished design changes are replaced too.',
        ]);

        return new HtmlString('<ul style="list-style:disc;padding-inline-start:1.25rem;text-align:start;display:grid;gap:.35rem">'
            .implode('', array_map(fn (string $item) => '<li>'.$item.'</li>', $items)).'</ul>');
    }
}
