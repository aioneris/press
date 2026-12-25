<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Resources\NewsletterIssueResource\Pages;
use App\Filament\Resources\NewsletterIssueResource\RelationManagers\DeliveriesRelationManager;
use App\Models\NewsletterIssue;
use App\Models\Post;
use App\Services\Newsletter\Newsletters;
use App\Support\Features;
use Closure;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Newsletters to subscribers: write one, or send a published post, to
 * everyone or to free or paid members only (App\Services\Newsletter\Newsletters).
 */
class NewsletterIssueResource extends Resource
{
    protected static ?string $model = NewsletterIssue::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-paper-airplane';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::GROW;

    protected static ?int $navigationSort = 0;

    protected static ?string $navigationLabel = 'Newsletters';

    protected static ?string $modelLabel = 'newsletter';

    protected static ?string $slug = 'newsletters';

    public static function shouldRegisterNavigation(): bool
    {
        return (Features::enabled(Features::NEWSLETTER) || NewsletterIssue::query()->exists()) && static::canViewAny();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(self::fields(
            posts: fn () => self::posts(),
            count: fn (string $audience) => app(Newsletters::class)->count($audience),
        ));
    }

    /**
     * The newsletter form.
     *
     * @param  Closure(): array<int|string, string>  $posts  Published posts, by ID.
     * @param  Closure(string): int  $count  How many subscribers an audience reaches.
     * @return list<Section>
     */
    public static function fields(Closure $posts, Closure $count): array
    {
        return [
            Section::make()->schema([
                TextInput::make('subject')->required()->maxLength(200)->placeholder('e.g. What we learned this month'),
                TextInput::make('preheader')->label('Preview text')->maxLength(200)
                    ->helperText('Mail apps show it after the subject. Leave it empty to show the start of the newsletter.'),
                Select::make('post_id')->label('Send a post')->placeholder('None: only what you write below')
                    ->options(fn () => $posts())->searchable()
                    ->helperText('The newsletter shows its title, summary and picture, with a link to read it on your website. Members-only posts still ask readers to sign in.'),
                MarkdownEditor::make('body')->label('Your message')
                    ->toolbarButtons([['bold', 'italic', 'link'], ['heading', 'blockquote', 'bulletList', 'orderedList'], ['undo', 'redo']])
                    ->maxLength(100000)
                    ->requiredWithout('post_id')
                    ->validationMessages(['required_without' => 'Write something, or choose a post to send.']),
                Radio::make('audience')->label('Send to')->required()->default(NewsletterIssue::ALL)
                    ->options(fn () => collect(NewsletterIssue::AUDIENCES)->mapWithKeys(fn (string $label, string $key) => [$key => $label.' ('.number_format($count($key)).')'])->all())
                    ->helperText('Paid means the subscriber\'s email address belongs to an account with a paid plan or a trial of one. Subscribers who bounced, complained or have not confirmed are never counted.'),
            ]),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('subject')->searchable()->weight('semibold')->wrap()
                    ->description(fn (NewsletterIssue $record) => NewsletterIssue::AUDIENCES[$record->audience] ?? null),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => NewsletterIssue::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        NewsletterIssue::SENT => 'success',
                        NewsletterIssue::SENDING, NewsletterIssue::SCHEDULED => 'info',
                        NewsletterIssue::FAILED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('when')->label('When')
                    ->state(fn (NewsletterIssue $record) => $record->finished_at ?? $record->started_at ?? $record->scheduled_at)
                    ->dateTime()->placeholder('Not sent'),
                TextColumn::make('sent')->label('Sent')
                    ->state(fn (NewsletterIssue $record) => $record->recipients === 0 ? null : number_format($record->sent).' of '.number_format($record->recipients))
                    ->placeholder('—'),
            ])
            ->emptyStateIcon('heroicon-o-paper-airplane')
            ->emptyStateHeading('No newsletters yet')
            ->emptyStateDescription('Write to your subscribers, or send them a post. It goes out with your own mail service.');
    }

    public static function getRelations(): array
    {
        return [DeliveriesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNewsletters::route('/'),
            'create' => Pages\CreateNewsletter::route('/create'),
            'edit' => Pages\EditNewsletter::route('/{record}/edit'),
        ];
    }

    /**
     * Published posts, newest first.
     *
     * @return array<int, string>
     */
    public static function posts(): array
    {
        return Post::query()->whereNotNull('published_slug')->with('publishedVersion')
            ->orderByDesc('first_published_at')->orderByDesc('id')->limit(200)->get()
            ->mapWithKeys(fn (Post $post) => [$post->getKey() => (string) ($post->publishedVersion?->get('title') ?: $post->draft_title ?: 'Untitled')])
            ->all();
    }
}
