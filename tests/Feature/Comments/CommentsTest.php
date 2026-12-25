<?php

use App\Enums\CommentStatus;
use App\Filament\Resources\CommentResource;
use App\Filament\Resources\CommentResource\Pages\ListComments;
use App\Filament\Resources\PostResource\Pages\CreatePost;
use App\Filament\Resources\PostResource\Pages\EditPost;
use App\Filament\Resources\PostResource\RelationManagers\CommentsRelationManager;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use App\Services\Comments\Comments;
use App\Services\Forms\FormSubmitter;
use App\Support\Features;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->post = publishContent(Post::class, postInput());
});

function member(): User
{
    return User::factory()->create(['email_verified_at' => now()]);
}

function comment(Post $post, array $overrides = []): Comment
{
    return Comment::query()->create([
        'post_id' => $post->getKey(),
        'author_name' => 'Ada Reader',
        'author_email' => 'ada@example.com',
        'body' => 'A thoughtful comment.',
        'status' => CommentStatus::Approved,
        ...$overrides,
    ]);
}

test('a signed-in member comments, and it waits for approval but they can see it', function () {
    $member = member();

    $this->actingAs($member)
        ->post('/blog/first-post/comments', ['body' => 'Lovely post, thank you.'])
        ->assertRedirect()
        ->assertSessionHas('status', 'Thanks! Your comment will appear once it is approved.');

    $comment = Comment::query()->sole();
    expect($comment->status)->toBe(CommentStatus::Pending)
        ->and($comment->author_name)->toBe($member->name)
        ->and($comment->user_id)->toBe($member->id);

    $this->actingAs($member)->get('/blog/first-post')
        ->assertInertia(fn (Assert $page) => $page->where('comments.items.0.body', 'Lovely post, thank you.')
            ->where('comments.items.0.pending', true)
            ->where('comments.count', 0)
            ->where('comments.can_comment', true));

    // Other people do not see it until it is approved.
    auth()->logout();
    $this->get('/blog/first-post')->assertInertia(fn (Assert $page) => $page->where('comments.items', [])->where('comments.can_comment', false));

    $comment->approve(null);
    $this->get('/blog/first-post')->assertInertia(fn (Assert $page) => $page->where('comments.count', 1)->where('comments.items.0.author', $member->name));
});

test('replies go one level deep and only to approved comments', function () {
    $member = member();
    $top = comment($this->post);
    $reply = comment($this->post, ['parent_id' => $top->id, 'body' => 'First reply']);

    // A reply to a reply joins the same thread.
    $this->actingAs($member)->post('/blog/first-post/comments', ['body' => 'Another reply', 'parent_id' => $reply->id]);
    expect(Comment::query()->latest('id')->first()->parent_id)->toBe($top->id);

    $hidden = comment($this->post, ['status' => CommentStatus::Pending]);
    $this->actingAs($member)->post('/blog/first-post/comments', ['body' => 'Hello there', 'parent_id' => $hidden->id])
        ->assertSessionHasErrors('parent_id');
});

test('moderators are published straight away, and the site can skip or relax approval', function () {
    $this->actingAs(cmsUser('editor'))->post('/blog/first-post/comments', ['body' => 'From the team.']);
    expect(Comment::query()->sole()->status)->toBe(CommentStatus::Approved);

    $member = member();
    setSetting(Comments::APPROVAL, 'first');
    $this->actingAs($member)->post('/blog/first-post/comments', ['body' => 'My first comment']);
    $first = Comment::query()->where('user_id', $member->id)->sole();
    expect($first->status)->toBe(CommentStatus::Pending);

    $first->approve(null);
    $this->actingAs($member)->post('/blog/first-post/comments', ['body' => 'My second comment']);
    expect(Comment::query()->where('user_id', $member->id)->latest('id')->first()->status)->toBe(CommentStatus::Approved);

    setSetting(Comments::APPROVAL, 'none');
    $this->actingAs(member())->post('/blog/first-post/comments', ['body' => 'Straight in'])->assertSessionHas('status', 'Your comment is published.');
});

test('visitors comment only when the site allows it, with a name, email and spam checks', function () {
    $this->post('/blog/first-post/comments', ['body' => 'Hi'])->assertForbidden();

    setSetting(Comments::GUESTS, 'true');
    $token = Crypt::encryptString((string) (time() - 10));

    $this->post('/blog/first-post/comments', ['body' => 'Nice read', 'token' => $token])->assertSessionHasErrors(['name', 'email']);

    $this->post('/blog/first-post/comments', ['body' => 'Nice read', 'name' => 'Visitor', 'email' => 'Visitor@Example.com', 'token' => $token])->assertRedirect();
    expect(Comment::query()->sole())->author_email->toBe('visitor@example.com')->user_id->toBeNull();

    // The honeypot and a form sent too quickly are quietly dropped.
    $this->post('/blog/first-post/comments', ['body' => 'Buy now', 'name' => 'Bot', 'email' => 'bot@example.com', 'token' => $token, FormSubmitter::HONEYPOT => 'x']);
    $this->post('/blog/first-post/comments', ['body' => 'Buy now', 'name' => 'Bot', 'email' => 'bot@example.com', 'token' => Crypt::encryptString((string) time())]);
    expect(Comment::query()->count())->toBe(1);
});

test('the same comment sent twice is stored once, and text is kept plain', function () {
    $member = member();
    $this->actingAs($member)->post('/blog/first-post/comments', ['body' => "<b>Bold</b>\n\n\n\nclaim"]);
    $this->actingAs($member)->post('/blog/first-post/comments', ['body' => "<b>Bold</b>\n\n\n\nclaim"]);

    expect(Comment::query()->count())->toBe(1)
        ->and(Comment::query()->sole()->body)->toBe("<b>Bold</b>\n\nclaim");
});

test('comments can be turned off for one post or the whole site', function () {
    $this->post->forceFill(['comments_enabled' => false])->save();

    $this->get('/blog/first-post')->assertInertia(fn (Assert $page) => $page->where('comments', null));
    $this->actingAs(member())->post('/blog/first-post/comments', ['body' => 'Hello there'])->assertForbidden();

    $this->post->forceFill(['comments_enabled' => true])->save();
    setSetting(Features::COMMENTS, 'false');

    $this->get('/blog/first-post')->assertInertia(fn (Assert $page) => $page->where('comments', null));
    $this->actingAs(member())->post('/blog/first-post/comments', ['body' => 'Hello there'])->assertNotFound();
});

test('nobody comments on a post they cannot read', function () {
    $private = publishContent(Post::class, postInput(['title' => 'Members', 'slug' => 'members-only', 'visibility' => 'members']));

    $this->post('/blog/members-only/comments', ['body' => 'Hello'])->assertForbidden();
    expect($private->comments()->count())->toBe(0);
});

test('members remove their own comments, which go to the trash', function () {
    $member = member();
    $mine = comment($this->post, ['user_id' => $member->id]);
    $theirs = comment($this->post);

    $this->actingAs($member)->delete("/comments/{$theirs->id}")->assertForbidden();
    $this->actingAs($member)->delete("/comments/{$mine->id}")->assertRedirect();

    expect(Comment::query()->find($mine->id))->toBeNull()
        ->and(Comment::withTrashed()->find($mine->id)->trashed())->toBeTrue();
});

test('the member dashboard lists their comments and where each stands', function () {
    $member = member();
    comment($this->post, ['user_id' => $member->id, 'body' => 'Waiting one', 'status' => CommentStatus::Pending]);
    comment($this->post, ['user_id' => $member->id, 'body' => 'Published one']);

    $this->actingAs($member)->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('comments.total', 2)
            ->where('comments.waiting', 1)
            ->has('comments.items', 2)
            ->where('comments.items.1.post_title', 'First post'));
});

test('the post form turns comments off at creation, straight away', function () {
    $this->actingAs(cmsUser('editor'));

    Livewire::test(CreatePost::class)
        ->fillForm(['title' => 'Quiet post', 'slug' => 'quiet-post', 'comments_enabled' => false, 'blocks' => []])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Post::query()->where('draft_slug', 'quiet-post')->sole()->comments_enabled)->toBeFalse();

    Livewire::test(EditPost::class, ['record' => $this->post->getRouteKey()])
        ->assertFormSet(['comments_enabled' => true])
        ->fillForm(['comments_enabled' => false])
        ->call('save');

    expect($this->post->refresh()->comments_enabled)->toBeFalse();
});

test('a post\'s comments show at the bottom of its edit page, where they are moderated', function () {
    $this->actingAs(cmsUser('editor'));
    $waiting = comment($this->post, ['status' => CommentStatus::Pending, 'body' => 'Please approve me']);
    $other = comment(publishContent(Post::class, postInput(['title' => 'Other', 'slug' => 'other'])), ['body' => 'On another post']);

    Livewire::test(CommentsRelationManager::class, ['ownerRecord' => $this->post, 'pageClass' => EditPost::class])
        ->assertCanSeeTableRecords([$waiting])
        ->assertCanNotSeeTableRecords([$other])
        ->callAction(TestAction::make('approve')->table($waiting));

    expect($waiting->refresh()->status)->toBe(CommentStatus::Approved);
});

test('moderators approve, reply, mark spam and trash comments in bulk from the Comments list', function () {
    $moderator = cmsUser('editor');
    $this->actingAs($moderator);
    $a = comment($this->post, ['status' => CommentStatus::Pending]);
    $b = comment($this->post, ['status' => CommentStatus::Pending, 'body' => 'Second']);

    Livewire::test(ListComments::class)
        ->assertCanSeeTableRecords([$a, $b])
        ->selectTableRecords([$a, $b])
        ->callAction(TestAction::make('approveSelected')->table()->bulk());

    expect($a->refresh()->isApproved())->toBeTrue()->and($b->refresh()->isApproved())->toBeTrue();

    Livewire::test(ListComments::class)
        ->set('activeTab', 'all')
        ->callAction(TestAction::make('reply')->table($a), ['body' => 'Thanks for reading!']);

    $reply = Comment::query()->where('parent_id', $a->id)->sole();
    expect($reply->user_id)->toBe($moderator->id)->and($reply->isApproved())->toBeTrue();

    Livewire::test(ListComments::class)
        ->set('activeTab', 'all')
        ->selectTableRecords([$b])
        ->callAction(TestAction::make('spamSelected')->table()->bulk())
        ->selectTableRecords([$a])
        ->callAction(TestAction::make('delete')->table()->bulk());

    expect($b->refresh()->status)->toBe(CommentStatus::Spam)
        ->and(Comment::withTrashed()->find($a->id)->trashed())->toBeTrue();
});

test('comment settings switch comments, approval and visitors', function () {
    $this->actingAs(cmsUser('administrator'));

    Livewire::test(ListComments::class)
        ->callAction('settings', ['enabled' => false, 'approval' => 'first', 'guests' => true])
        ->assertHasNoActionErrors();

    $comments = app(Comments::class);
    expect($comments->enabled())->toBeFalse()
        ->and($comments->approval())->toBe('first')
        ->and($comments->guestsAllowed())->toBeTrue();
});

test('the Comments menu sits under Grow with a count of comments waiting, for moderators only', function () {
    comment($this->post, ['status' => CommentStatus::Pending]);

    expect(CommentResource::getNavigationGroup())->toBe('Grow')
        ->and(CommentResource::getNavigationParentItem())->toBeNull()
        ->and(CommentResource::getNavigationBadge())->toBe('1')
        ->and(CommentResource::canCreate())->toBeFalse();

    $this->actingAs(member());
    expect(CommentResource::canViewAny())->toBeFalse();

    $this->actingAs(cmsUser('editor'));
    expect(CommentResource::canViewAny())->toBeTrue();
});
