<?php

use App\Filament\Resources\NewsletterIssueResource;
use App\Filament\Resources\NewsletterIssueResource\Pages\CreateNewsletter;
use App\Filament\Resources\NewsletterIssueResource\Pages\EditNewsletter;
use App\Mail\NewsletterIssueMail;
use App\Models\CustomerSubscription;
use App\Models\NewsletterDelivery;
use App\Models\NewsletterIssue;
use App\Models\NewsletterSubscriber;
use App\Models\NewsletterSuppression;
use App\Models\Post;
use App\Models\User;
use App\Services\Newsletter\Newsletters;
use App\Services\Newsletter\NewsletterSubscriptions;
use App\Services\Newsletter\Suppressions;
use App\Support\Features;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    setSetting(Features::NEWSLETTER, 'true');
    $this->admin = cmsUser('administrator');
});

function subscriber(string $email, string $status = NewsletterSubscriber::SUBSCRIBED): NewsletterSubscriber
{
    return NewsletterSubscriber::query()->create(['email' => $email, 'status' => $status, 'confirmed_at' => now()]);
}

test('a newsletter goes to every confirmed subscriber once, each with their own one-click unsubscribe link', function () {
    Mail::fake();
    $ada = subscriber('ada@example.com');
    subscriber('bola@example.com');
    subscriber('waiting@example.com', NewsletterSubscriber::PENDING);
    subscriber('gone@example.com', NewsletterSubscriber::UNSUBSCRIBED);
    subscriber('bounced@example.com');
    NewsletterSuppression::query()->create(['email' => 'bounced@example.com', 'reason' => NewsletterSuppression::BOUNCE]);
    $newsletters = app(Newsletters::class);

    $issue = $newsletters->save($this->admin, ['subject' => 'June letter', 'body' => "Hello **friends**.\n\n<script>alert(1)</script>"]);
    expect($newsletters->count(NewsletterIssue::ALL))->toBe(2);

    $newsletters->send($this->admin, $issue);
    // It cannot go out twice.
    expect(fn () => $newsletters->send($this->admin, $issue->refresh()))->toThrow(ValidationException::class, 'It has been sent already.');

    expect($issue->refresh())->status->toBe(NewsletterIssue::SENT)->recipients->toBe(2)->sent->toBe(2)->failed->toBe(0)
        ->and(NewsletterDelivery::query()->pluck('email')->sort()->values()->all())->toBe(['ada@example.com', 'bola@example.com']);
    Mail::assertSentCount(2);
    Mail::assertSent(NewsletterIssueMail::class, function (NewsletterIssueMail $mail) use ($ada) {
        $html = $mail->render();
        $headers = $mail->headers()->text;

        return $mail->hasTo('ada@example.com')
            && $headers['List-Unsubscribe'] === '<'.$ada->unsubscribeUrl().'>'
            && $headers['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click'
            && str_contains($html, '<strong>friends</strong>')
            && ! str_contains($html, '<script>')
            && str_contains($html, e($ada->unsubscribeUrl()));
    });
});

test('free and paid audiences are told apart by the accounts the addresses belong to', function () {
    $paid = User::factory()->create(['email' => 'paid@example.com']);
    CustomerSubscription::factory()->create(['user_id' => $paid->id, 'amount' => 900]);
    $free = User::factory()->create(['email' => 'free@example.com']);
    CustomerSubscription::factory()->create(['user_id' => $free->id, 'amount' => 0]);
    $ended = User::factory()->create(['email' => 'ended@example.com']);
    CustomerSubscription::factory()->canceled()->create(['user_id' => $ended->id, 'amount' => 900, 'ended_at' => now()->subDay()]);
    foreach (['paid@example.com', 'free@example.com', 'ended@example.com', 'reader@example.com'] as $email) {
        subscriber($email);
    }
    $newsletters = app(Newsletters::class);

    expect($newsletters->audience(NewsletterIssue::PAID)->pluck('email')->all())->toBe(['paid@example.com'])
        ->and($newsletters->audience(NewsletterIssue::FREE)->pluck('email')->sort()->values()->all())->toBe(['ended@example.com', 'free@example.com', 'reader@example.com'])
        ->and($newsletters->count(NewsletterIssue::ALL))->toBe(4);
});

test('a post is sent with its title, summary and link, and only while it is published', function () {
    Mail::fake();
    subscriber('ada@example.com');
    $post = publishContent(Post::class, postInput(['title' => 'Why we write', 'slug' => 'why-we-write', 'excerpt' => 'A short answer.']));
    $newsletters = app(Newsletters::class);

    $issue = $newsletters->save($this->admin, ['subject' => 'New essay', 'post_id' => $post->id]);
    $newsletters->send($this->admin, $issue);

    Mail::assertSent(NewsletterIssueMail::class, fn (NewsletterIssueMail $mail) => str_contains($mail->render(), 'Why we write')
        && str_contains($mail->render(), 'A short answer.') && str_contains($mail->render(), route('blog.show', ['slug' => 'why-we-write'])));

    expect(fn () => $newsletters->save($this->admin, ['subject' => 'Nothing in it']))->toThrow(ValidationException::class);
});

test('nothing is sent while newsletters are off, and a scheduled one goes out when its time comes', function () {
    Mail::fake();
    subscriber('ada@example.com');
    $newsletters = app(Newsletters::class);
    $issue = $newsletters->save($this->admin, ['subject' => 'Later', 'body' => 'Hi']);

    setSetting(Features::NEWSLETTER, 'false');
    expect(fn () => $newsletters->send($this->admin, $issue))->toThrow(ValidationException::class, 'Newsletters are switched off');

    setSetting(Features::NEWSLETTER, 'true');
    $newsletters->schedule($this->admin, $issue, now()->addHour());
    expect($newsletters->startDue())->toBe(0);
    Mail::assertNothingSent();

    $this->travel(61)->minutes();
    expect($newsletters->startDue())->toBe(1)->and($issue->refresh()->status)->toBe(NewsletterIssue::SENT);
    Mail::assertSentCount(1);
});

test('a subscriber who unsubscribes after it started is left out', function () {
    Mail::fake();
    subscriber('ada@example.com');
    $bola = subscriber('bola@example.com');
    $issue = app(Newsletters::class)->save($this->admin, ['subject' => 'Hi', 'body' => 'Hi']);
    $issue->forceFill(['status' => NewsletterIssue::SENDING])->save();
    NewsletterDelivery::query()->insert(collect(['ada@example.com', 'bola@example.com'])->map(fn (string $email) => [
        'issue_id' => $issue->id, 'subscriber_id' => NewsletterSubscriber::query()->where('email', $email)->value('id'), 'email' => $email, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
    ])->all());
    app(NewsletterSubscriptions::class)->unsubscribe($bola);

    app(Newsletters::class)->prepare($issue);

    expect(NewsletterDelivery::query()->where('email', 'bola@example.com')->value('status'))->toBe(NewsletterDelivery::SKIPPED)
        ->and($issue->refresh()->status)->toBe(NewsletterIssue::SENT);
    Mail::assertSentCount(1);
});

test('mail apps unsubscribe with one click, without a form token', function () {
    $ada = subscriber('ada@example.com');

    $this->post($ada->unsubscribeUrl(), ['List-Unsubscribe' => 'One-Click'])->assertOk();

    expect($ada->refresh()->status)->toBe(NewsletterSubscriber::UNSUBSCRIBED);
});

test('bounces and complaints from the mail service stop newsletters to those addresses', function () {
    subscriber('ada@example.com');
    subscriber('bola@example.com');
    subscriber('chidi@example.com');
    $suppressions = app(Suppressions::class);
    $url = fn (string $provider) => $suppressions->webhookUrl($provider);

    $this->postJson('/webhooks/mail/resend/wrong-token', ['type' => 'email.bounced'])->assertNotFound();
    $this->postJson($url('resend'), ['type' => 'email.bounced', 'data' => ['to' => ['ada@example.com'], 'bounce' => ['type' => 'Transient']]])->assertOk()->assertJsonPath('suppressed', 0);
    $this->postJson($url('resend'), ['type' => 'email.bounced', 'data' => ['to' => ['ada@example.com'], 'bounce' => ['type' => 'Permanent', 'message' => 'No such mailbox']]])->assertJsonPath('suppressed', 1);
    $this->postJson($url('postmark'), ['RecordType' => 'SpamComplaint', 'Email' => 'bola@example.com'])->assertJsonPath('suppressed', 1);
    $this->postJson($url('mailgun'), ['event-data' => ['event' => 'failed', 'severity' => 'permanent', 'recipient' => 'chidi@example.com']])->assertJsonPath('suppressed', 1);
    $this->postJson($url('mailgun'), ['event-data' => ['event' => 'delivered', 'recipient' => 'chidi@example.com']])->assertJsonPath('suppressed', 0);

    expect(NewsletterSuppression::query()->orderBy('email')->pluck('reason', 'email')->all())->toBe(['ada@example.com' => 'bounce', 'bola@example.com' => 'complaint', 'chidi@example.com' => 'bounce'])
        // A complaint also unsubscribes.
        ->and(NewsletterSubscriber::query()->where('email', 'bola@example.com')->value('status'))->toBe(NewsletterSubscriber::UNSUBSCRIBED)
        ->and(app(Newsletters::class)->count(NewsletterIssue::ALL))->toBe(0);

    // Confirming again shows the address works.
    app(NewsletterSubscriptions::class)->confirm(NewsletterSubscriber::query()->where('email', 'bola@example.com')->sole());
    expect($suppressions->suppressed('bola@example.com'))->toBeFalse();
});

test('newsletters are written, tested and sent from the admin by those allowed to', function () {
    Mail::fake();
    subscriber('ada@example.com');
    $this->actingAs($this->admin);

    $this->get(NewsletterIssueResource::getUrl())->assertOk()->assertSee('Write a newsletter');
    Livewire::test(CreateNewsletter::class)
        ->fillForm(['subject' => 'Hello', 'body' => 'First letter', 'audience' => NewsletterIssue::ALL])
        ->call('create')
        ->assertHasNoFormErrors();
    $issue = NewsletterIssue::query()->sole();

    Livewire::test(EditNewsletter::class, ['record' => $issue->id])
        ->assertSee('A draft')
        ->callAction('test', ['email' => 'me@example.com'])
        ->assertNotified('Test sent')
        ->callAction('send')
        ->assertNotified('On its way');

    expect($issue->refresh()->status)->toBe(NewsletterIssue::SENT);
    Mail::assertSent(NewsletterIssueMail::class, fn (NewsletterIssueMail $mail) => $mail->hasTo('me@example.com') && $mail->subscriber === null);

    $this->actingAs(cmsUser('editor'))->get(NewsletterIssueResource::getUrl())->assertForbidden();
});
