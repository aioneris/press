<?php

namespace App\Services\Apps;

use App\Enums\DraftStatus;
use App\Enums\EntryFieldType;
use App\Models\AuditEvent;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Media;
use App\Models\User;
use App\Services\Automations\Definition;
use App\Services\Automations\Outbox;
use App\Services\Content\ContentDraftService;
use App\Services\Media\MediaUploader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Entries members submit, such as a job an employer wants to advertise.
 * What they send is always a draft in review: an editor publishes it, and
 * a later change leaves the live version alone until it is approved.
 */
class MemberEntries extends ContentDraftService
{
    /** Parts of every entry a member can fill in, besides the collection's own fields. */
    public const BUILT_IN = ['title', 'summary', 'image'];

    /** Set while submit() has checked the access rules itself. */
    private bool $checked = false;

    /**
     * @param  Entry|null  $entry  Null to submit a new one.
     * @param  array{title?: string|null, summary?: string|null, image?: int|null}  $builtIn  The ones the form asked for.
     * @param  array<string, mixed>  $values  The fields the form asked for, as stored.
     * @param  array<string, UploadedFile>  $uploads
     * @param  array<string, list<int>>  $given  Links the page filled in (Relationships::check()).
     *
     * @throws ValidationException|AuthorizationException
     */
    public function submit(User $member, ContentCollection $collection, ?Entry $entry, array $builtIn, array $values, array $uploads, int $lockVersion = 0, array $given = []): Entry
    {
        $access = app(AccessRules::class);

        if ($collection->holdsRecords() || ! ($entry === null ? $access->canCreate($member, $collection) : $access->allowsEntry($member, $entry, 'update'))) {
            throw new AuthorizationException;
        }

        $fields = $collection->publicFields();

        if ($unknown = array_diff([...array_keys($values), ...array_keys($uploads)], [...array_keys($fields), 'image'])) {
            throw ValidationException::withMessages(['values' => 'Unknown field ['.implode(', ', $unknown).'].']);
        }

        $current = (array) $entry?->draftVersion?->content;
        $previous = (array) ($current['values'] ?? []);
        app(Relationships::class)->check(array_values($fields), $values, $previous, $member, given: $given);

        /** @var list<Media> $stored */
        $stored = [];

        try {
            foreach ($uploads as $key => $upload) {
                $stored[] = $media = $this->upload($member, $key, $key === 'image' ? EntryFieldType::Image->value : $fields[$key]['type'], $upload);
                $key === 'image' ? $builtIn['image'] = $media->getKey() : $values[$key] = $media->getKey();
            }

            return DB::transaction(fn () => $this->store($member, $collection, $entry, $current, $previous, $builtIn, $values, $lockVersion));
        } catch (Throwable $e) {
            foreach ($stored as $media) {
                Storage::disk($media->disk)->delete($media->filePaths());
                Media::query()->whereKey($media->getKey())->delete();
            }

            throw $e instanceof ValidationException ? $this->forForm($e) : $e;
        }
    }

    /**
     * Where a member's entry stands, in words for them.
     *
     * @return array{label: string, tone: 'good'|'waiting'|'plain'}
     */
    public static function status(Entry $entry): array
    {
        $live = $entry->isLive();
        $waiting = $entry->hasUnpublishedChanges() && $entry->draft_status !== DraftStatus::Draft;

        return match (true) {
            $entry->isArchived() => ['label' => __('Closed'), 'tone' => 'plain'],
            $live && $waiting => ['label' => __('Live, changes waiting for approval'), 'tone' => 'good'],
            $live => ['label' => __('Live'), 'tone' => 'good'],
            $waiting => ['label' => __('Waiting for approval'), 'tone' => 'waiting'],
            default => ['label' => __('Not published'), 'tone' => 'plain'],
        };
    }

    /**
     * What an editor wrote when sending the draft back, until it is sent in again.
     */
    public static function note(Entry $entry): ?string
    {
        if ($entry->draft_status !== DraftStatus::Draft || ! $entry->hasUnpublishedChanges()) {
            return null;
        }

        $event = AuditEvent::query()->where('subject_type', Entry::contentType())->where('subject_id', $entry->getKey())
            ->where('action', 'content.returned_to_draft')->latest('id')->first();

        return filled($note = $event?->properties['note'] ?? null) ? (string) $note : null;
    }

    protected function authorize(User $actor, string $ability, mixed $subject): void
    {
        if (! $this->checked) {
            parent::authorize($actor, $ability, $subject);
        }
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $builtIn
     * @param  array<string, mixed>  $values
     */
    private function store(User $member, ContentCollection $collection, ?Entry $entry, array $current, array $previous, array $builtIn, array $values, int $lockVersion): Entry
    {
        $new = $entry === null;
        $input = $new ? ['collection_id' => $collection->getKey()] : $this->inputFromSnapshot($current);
        unset($input['fields_version']);

        foreach (['title' => 'title', 'summary' => 'excerpt', 'image' => 'featured_image_id'] as $name => $key) {
            if (array_key_exists($name, $builtIn)) {
                $input[$key] = $builtIn[$name];
            }
        }

        $input['title'] = is_string($input['title'] ?? null) ? trim($input['title']) : '';

        if ($entry === null) {
            $slug = Str::limit(Str::slug($input['title']), 100, '') ?: Str::lower(Str::random(10));
            $input['slug'] = $this->freeSlug(Entry::class, trim($slug, '-'), $input);
        }

        $input['values'] = array_replace($previous, $values);
        $this->checked = true;
        // A field only staff fill in, or the form does not show, must not hold the member up. Publishing checks them all.
        $this->checkedFields = array_keys($values);

        try {
            if ($entry === null) {
                /** @var Entry $entry */
                $entry = $this->create($member, Entry::class, $input, 'Submitted by a member');
            } else {
                $this->saveDraft($member, $entry, $input, $lockVersion, 'Changed by a member');
            }
        } finally {
            $this->checked = false;
            $this->checkedFields = null;
        }

        $entry->forceFill(['draft_status' => DraftStatus::InReview])->save();
        $this->audit->record('content.submitted_for_review', $member, $entry, [], $entry->draftVersion()->first());

        if ($new) {
            app(Outbox::class)->record(Definition::CREATED, $entry);
        }

        return $entry;
    }

    private function upload(User $member, string $key, string $type, UploadedFile $file): Media
    {
        $uploader = app(MediaUploader::class);
        $errorKey = $key === 'image' ? 'image' : "values.{$key}";

        try {
            if ($type === EntryFieldType::Image->value && ! str_starts_with($uploader->check($file)['mime'], 'image/')) {
                throw ValidationException::withMessages(['file' => __('Choose a picture.')]);
            }

            return $uploader->uploadFromMember($member, $file);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([$errorKey => $e->validator->errors()->first()]);
        }
    }

    /**
     * Errors by the names the form uses.
     */
    private function forForm(ValidationException $e): ValidationException
    {
        $errors = [];

        foreach ($e->errors() as $key => $messages) {
            $errors[['excerpt' => 'values.summary', 'title' => 'values.title', 'slug' => 'values.title', 'image' => 'values.image', 'featured_image_id' => 'values.image'][$key] ?? $key] = $messages;
        }

        return ValidationException::withMessages($errors);
    }
}
