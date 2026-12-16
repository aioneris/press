<?php

namespace App\Templates;

use App\Models\Setting;
use App\Models\User;
use App\Services\Design\SiteDesignService;

/**
 * The website custom CSS a template ships (StarterTemplate::customCss()).
 *
 * CSS a template put in place belongs to the template until someone edits
 * it under Design > Custom CSS: until then installing a template replaces
 * it and seeding brings it up to date with the template's file. CSS the
 * site owner wrote or changed is theirs and is never replaced.
 */
final class TemplateStyling
{
    /** Fingerprint of the custom CSS a template last put in place. */
    public const SETTING = 'site.template_css';

    public function __construct(private readonly SiteDesignService $design) {}

    /**
     * The website custom CSS to save when installing a template.
     */
    public function forInstall(?string $current, StarterTemplate $template): ?string
    {
        return $this->ownedByTemplate($current) ? $template->customCss() : $current;
    }

    /**
     * Note the CSS a template has just put in place.
     */
    public function remember(?string $css): void
    {
        if (blank($css)) {
            Setting::query()->where('key', self::SETTING)->first()?->delete();

            return;
        }

        Setting::query()->updateOrCreate(
            ['key' => self::SETTING],
            ['value' => $this->fingerprint($css), 'type' => 'string', 'group' => 'site'],
        );
    }

    /**
     * Bring the site's custom CSS up to date with the template the site was
     * built from (run by the seeder). Returns whether anything changed.
     */
    public function sync(User $actor, StarterTemplate $template): bool
    {
        if (Setting::getValue(TemplateInstaller::SITE_TYPE) !== $template->key()) {
            return false;
        }

        $draft = $this->design->draft();
        $current = $draft['custom_css']['website'] ?? null;
        $css = $template->customCss();

        if ($current === $css) {
            // Already in step (installed before the fingerprint was kept, perhaps).
            $this->remember($css);

            return false;
        }

        if (! $this->ownedByTemplate($current)) {
            return false;
        }

        // Other design changes waiting to be published stay a draft.
        $publish = ! $this->design->state()->hasUnpublishedChanges();

        $draft['custom_css']['website'] = $css;
        $this->design->saveDraft($actor, $draft, $this->design->state()->lock_version, 'template');

        if ($publish) {
            $this->design->publish($actor, $this->design->state()->lock_version);
        }

        $this->remember($css);

        return true;
    }

    private function ownedByTemplate(?string $current): bool
    {
        if (blank($current)) {
            return true;
        }

        $installed = Setting::getValue(self::SETTING);

        return is_string($installed) && hash_equals($installed, $this->fingerprint($current));
    }

    private function fingerprint(string $css): string
    {
        return hash('sha256', trim($css));
    }
}
