<?php

use App\Http\Controllers\Admin\WebsiteExportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Media\PrivateMediaController;
use App\Http\Controllers\Website\AccountController;
use App\Http\Controllers\Website\AppDataController;
use App\Http\Controllers\Website\AppFileController;
use App\Http\Controllers\Website\BlogController;
use App\Http\Controllers\Website\CommentController;
use App\Http\Controllers\Website\ContentPasswordController;
use App\Http\Controllers\Website\DesignPreviewController;
use App\Http\Controllers\Website\DocsSearchController;
use App\Http\Controllers\Website\FormSubmissionController;
use App\Http\Controllers\Website\MailWebhookController;
use App\Http\Controllers\Website\NewsletterController;
use App\Http\Controllers\Website\PageController;
use App\Http\Controllers\Website\PreviewController;
use App\Http\Controllers\Website\SearchController;
use App\Http\Controllers\Website\SectionPreviewController;
use App\Http\Controllers\Website\SeoFilesController;
use App\Http\Middleware\EnsureUserIsVerified;
use App\Services\Newsletter\Suppressions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use STS\FilamentImpersonate\Facades\Impersonation;

Route::get('/', [PageController::class, 'home'])->name('home');

// Files for search engines and feed readers.
Route::get('sitemap.xml', [SeoFilesController::class, 'sitemap'])->name('website.sitemap');
Route::get('robots.txt', [SeoFilesController::class, 'robots'])->name('website.robots');
Route::get('feed.xml', [SeoFilesController::class, 'feed'])->middleware('feature:blog')->name('website.feed');

Route::post('forms/{form}', FormSubmissionController::class)
    ->whereNumber('form')
    ->middleware('throttle:form-submissions')
    ->name('website.forms.submit');

// Bounces and spam complaints from the mail service, which stop newsletters to those addresses.
Route::post('webhooks/mail/{provider}/{token}', MailWebhookController::class)
    ->whereIn('provider', array_keys(Suppressions::PROVIDERS))
    ->middleware('throttle:300,1')
    ->name('webhooks.mail');

// The unsubscribe link is also the one-click link mail apps post to (RFC 8058), so it takes no form token: its signature is the proof.
Route::prefix('newsletter')->name('website.newsletter.')->middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('confirm/{subscriber}', [NewsletterController::class, 'confirm'])->name('confirm');
    Route::get('unsubscribe/{subscriber}', [NewsletterController::class, 'unsubscribeForm'])->name('unsubscribe');
    Route::post('unsubscribe/{subscriber}', [NewsletterController::class, 'unsubscribe'])->name('unsubscribe.confirm');
});

Route::get('section-preview/{section}', SectionPreviewController::class)
    ->whereNumber('section')
    ->middleware(['auth', 'throttle:60,1'])
    ->name('website.section-preview');

Route::get('website-exports/{name}', WebsiteExportController::class)
    ->middleware(['auth', 'throttle:30,1'])
    ->name('website-exports.download');

Route::get('search', SearchController::class)->middleware('throttle:60,1')->name('website.search');
Route::get('search/docs', DocsSearchController::class)->middleware('throttle:120,1')->name('website.docs-search');

// The website's app: members add and change records and entries, and keep their account. Access
// rules decide each request; AccountController answers /account itself while apps are off.
Route::prefix('app-data')->name('website.app.')->middleware('feature:apps')->group(function () {
    Route::post('save', [AppDataController::class, 'save'])->middleware('throttle:app-writes')->name('save');
    Route::post('{collection}/{item}/move', [AppDataController::class, 'move'])->whereNumber('item')->middleware('throttle:app-writes')->name('move');
    Route::delete('{collection}/{item}', [AppDataController::class, 'delete'])->whereNumber('item')->middleware('throttle:app-writes')->name('delete');
    Route::get('files/{file}', AppFileController::class)->whereNumber('file')->middleware('throttle:120,1')->name('file');
    Route::get('sign-in', [AppDataController::class, 'signIn'])->name('sign-in');
});

Route::get('account', [AccountController::class, 'show'])->name('website.account');
Route::prefix('account')->name('website.account.')->middleware(['feature:apps', 'auth', 'throttle:30,1'])->group(function () {
    Route::post('roles/{role}', [AccountController::class, 'join'])->whereNumber('role')->name('join');
    Route::delete('roles/{role}', [AccountController::class, 'leave'])->whereNumber('role')->name('leave');
    Route::post('messages/read', [AccountController::class, 'readMessages'])->name('messages.read');
    Route::post('messages/{message}', [AccountController::class, 'openMessage'])->whereNumber('message')->name('messages.open');
    Route::delete('/', [AccountController::class, 'destroy'])->name('delete');
});

// Public website: blog, preview links and unlocking protected content.
Route::middleware('feature:blog')->prefix('blog')->name('blog.')->group(function () {
    Route::get('/', [BlogController::class, 'index'])->name('index');
    Route::get('category/{slug}', [BlogController::class, 'category'])->name('category');
    Route::get('tag/{slug}', [BlogController::class, 'tag'])->name('tag');
    Route::get('{slug}', [BlogController::class, 'show'])->name('show');
    Route::post('{slug}/comments', [CommentController::class, 'store'])->middleware(['feature:comments', 'throttle:comments'])->name('comments.store');
});

Route::delete('comments/{comment}', [CommentController::class, 'destroy'])
    ->whereNumber('comment')
    ->middleware(['auth', 'throttle:30,1'])
    ->name('comments.destroy');

Route::get('preview/{token}', PreviewController::class)
    ->middleware('throttle:60,1')
    ->name('website.preview');

// Previewing an unpublished website design (theme, header, footer, menus).
Route::prefix('design-preview')->name('design.preview.')->middleware('throttle:60,1')->group(function () {
    Route::get('start', [DesignPreviewController::class, 'start'])->middleware('auth')->name('start');
    Route::get('exit', [DesignPreviewController::class, 'exit'])->name('exit');
    Route::get('components', [DesignPreviewController::class, 'components'])->name('components');
    Route::get('{token}', [DesignPreviewController::class, 'link'])->name('link');
});

Route::post('unlock/{type}/{id}', ContentPasswordController::class)
    ->whereIn('type', ['page', 'post', 'entry'])
    ->whereNumber('id')
    ->middleware('throttle:content-password')
    ->name('website.unlock');

Route::get('media/private/{media}', PrivateMediaController::class)
    ->middleware('signed')
    ->name('media.private');

Route::middleware(['auth'])->group(function () {
    // Member dashboard: only while member accounts are switched on.
    Route::middleware([
        'members',
        EnsureUserIsVerified::class,
    ])->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
    });

    // Impersonation “leave” (only needs auth)
    Route::get('impersonate/leave', function () {
        if (Impersonation::isImpersonating()) {
            Session::forget('impersonator_id');
            Impersonation::leave();
        } elseif (Session::has('impersonator_id')) {
            $impersonatedId = Auth::id();
            $impersonatorId = Session::pull('impersonator_id');

            Auth::loginUsingId($impersonatorId);

            Log::info('User impersonation stopped.', [
                'impersonator_id' => $impersonatorId,
                'impersonated_id' => $impersonatedId,
            ]);
        }

        return redirect('/admin');
    })->name('impersonate.leave');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';

if (config('billing.enabled')) {
    require __DIR__.'/billing.php';
}

// Pages at /{slug}. Must stay last so it never shadows an application route.
Route::fallback([PageController::class, 'show'])->name('website.page');
