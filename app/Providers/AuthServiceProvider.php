<?php

namespace App\Providers;

use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\AuditEvent;
use App\Models\Automation;
use App\Models\BillingPayment;
use App\Models\Category;
use App\Models\Comment;
use App\Models\ContentCollection;
use App\Models\CustomerSubscription;
use App\Models\Entry;
use App\Models\ErrorPage;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\Media;
use App\Models\NewsletterIssue;
use App\Models\NewsletterSubscriber;
use App\Models\Page;
use App\Models\Post;
use App\Models\Redirect;
use App\Models\ReusableSection;
use App\Models\SubscriptionPlan;
use App\Models\Tag;
use App\Models\User;
use App\Policies\AppRecordPolicy;
use App\Policies\AppRolePolicy;
use App\Policies\AuditEventPolicy;
use App\Policies\AutomationPolicy;
use App\Policies\BillingPaymentPolicy;
use App\Policies\CommentPolicy;
use App\Policies\ContentCollectionPolicy;
use App\Policies\EntryPolicy;
use App\Policies\ErrorPagePolicy;
use App\Policies\FormPolicy;
use App\Policies\MediaPolicy;
use App\Policies\NewsletterIssuePolicy;
use App\Policies\PagePolicy;
use App\Policies\PlanPolicy;
use App\Policies\PostPolicy;
use App\Policies\RedirectPolicy;
use App\Policies\ReusableSectionPolicy;
use App\Policies\SubscriptionPolicy;
use App\Policies\TaxonomyPolicy;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Class AuthServiceProvider.
 */
class AuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(CustomerSubscription::class, SubscriptionPolicy::class);
        Gate::policy(BillingPayment::class, BillingPaymentPolicy::class);
        Gate::policy(SubscriptionPlan::class, PlanPolicy::class);
        Gate::policy(Page::class, PagePolicy::class);
        Gate::policy(Post::class, PostPolicy::class);
        Gate::policy(ContentCollection::class, ContentCollectionPolicy::class);
        Gate::policy(Entry::class, EntryPolicy::class);
        Gate::policy(AppRecord::class, AppRecordPolicy::class);
        Gate::policy(AppRole::class, AppRolePolicy::class);
        Gate::policy(Automation::class, AutomationPolicy::class);
        Gate::policy(Media::class, MediaPolicy::class);
        Gate::policy(Category::class, TaxonomyPolicy::class);
        Gate::policy(Tag::class, TaxonomyPolicy::class);
        Gate::policy(AuditEvent::class, AuditEventPolicy::class);
        Gate::policy(Redirect::class, RedirectPolicy::class);
        Gate::policy(ReusableSection::class, ReusableSectionPolicy::class);
        Gate::policy(Form::class, FormPolicy::class);
        Gate::policy(FormSubmission::class, FormPolicy::class);
        Gate::policy(NewsletterSubscriber::class, FormPolicy::class);
        Gate::policy(NewsletterIssue::class, NewsletterIssuePolicy::class);
        Gate::policy(ErrorPage::class, ErrorPagePolicy::class);
        Gate::policy(Comment::class, CommentPolicy::class);

        Gate::before(function ($user, string $ability) {
            if (! config('filament-shield.super_admin.enabled')) {
                return null;
            }

            if ($ability === 'accessPanel') {
                return null;
            }

            return $user->isSuperAdmin() ? true : null;
        });
    }
}
