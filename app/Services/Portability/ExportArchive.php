<?php

namespace App\Services\Portability;

use App\Enums\CommentStatus;
use App\Models\ContentCollection;
use App\Models\Form;
use App\Services\Automations\Automations;
use App\Services\Collections\EntryFields;
use App\Services\Comments\Comments;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use ZipArchive;

/**
 * An export archive, opened and checked before anything is read from it.
 *
 * Only the entries the format defines are accepted, so a name like
 * "../../.env" or "/etc/passwd" is refused rather than resolved, and
 * nothing is ever extracted to disk by name. Sizes and compression ratios
 * are checked so a small archive cannot unpack into gigabytes.
 */
final class ExportArchive
{
    /** @var array<string, mixed> */
    public array $manifest = [];

    /** @var array<string, mixed> */
    public array $content = [];

    /** @var array<string, int> Entry name => unpacked size. */
    private array $entries = [];

    private ZipArchive $zip;

    /**
     * @throws ImportException
     */
    public static function open(string $path): self
    {
        $archive = new self;
        $archive->zip = new ZipArchive;

        if (! is_file($path) || $archive->zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ImportException(['This is not a Press by C export file (a .zip made by Import and export).']);
        }

        $archive->checkEntries();
        $archive->manifest = $archive->json(ExportFormat::MANIFEST);
        $archive->checkManifest();
        $archive->content = $archive->json(ExportFormat::CONTENT);
        $archive->checkContent();

        return $archive;
    }

    public function has(string $entry): bool
    {
        return isset($this->entries[$entry]);
    }

    /**
     * Contents of a media entry, or null when the archive does not hold it.
     */
    public function file(string $entry): ?string
    {
        if (! $this->has($entry) || ! str_starts_with($entry, 'media/')) {
            return null;
        }

        $contents = $this->zip->getFromName($entry, $this->entries[$entry]);

        return is_string($contents) ? $contents : null;
    }

    public function close(): void
    {
        $this->zip->close();
    }

    private function checkEntries(): void
    {
        if ($this->zip->numFiles > ExportFormat::MAX_ENTRIES) {
            throw new ImportException(['The archive holds too many files.']);
        }

        $total = 0;
        $maxMedia = (int) config('cms.media.max_upload_kb') * 1024;

        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $stat = $this->zip->statIndex($i);

            if ($stat === false) {
                throw new ImportException(['The archive is damaged.']);
            }

            $name = (string) $stat['name'];

            if ($name === 'media/') {
                continue;
            }

            if (preg_match(ExportFormat::ENTRY_PATTERN, $name) !== 1) {
                throw new ImportException(['The archive holds a file that is not part of an export: '.mb_substr($name, 0, 120)]);
            }

            // A media entry must carry an extension the media library accepts.
            if (str_starts_with($name, 'media/') && ! in_array(pathinfo($name, PATHINFO_EXTENSION), array_values((array) config('cms.media.allowed_types')), true)) {
                throw new ImportException(['The archive holds a file that is not part of an export: '.mb_substr($name, 0, 120)]);
            }

            if (isset($this->entries[$name])) {
                throw new ImportException(["The archive holds {$name} twice."]);
            }

            $size = (int) $stat['size'];
            $packed = max(1, (int) $stat['comp_size']);
            $limit = str_starts_with($name, 'media/') ? $maxMedia : ExportFormat::MAX_JSON_BYTES;

            if ($size > $limit) {
                throw new ImportException(["{$name} is larger than allowed."]);
            }

            if ($size > 1024 * 1024 && $size / $packed > ExportFormat::MAX_COMPRESSION_RATIO) {
                throw new ImportException(["{$name} is compressed suspiciously well, so it was not opened."]);
            }

            $total += $size;
            $this->entries[$name] = $size;
        }

        if ($total > ExportFormat::MAX_TOTAL_BYTES) {
            throw new ImportException(['The archive is larger than allowed.']);
        }

        foreach ([ExportFormat::MANIFEST, ExportFormat::CONTENT] as $required) {
            if (! isset($this->entries[$required])) {
                throw new ImportException(["The archive has no {$required}, so it is not a Press by C export."]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $entry): array
    {
        $raw = $this->zip->getFromName($entry, $this->entries[$entry]);
        $data = is_string($raw) ? json_decode($raw, true, 64) : null;

        if (! is_array($data) || array_is_list($data) && $data !== []) {
            throw new ImportException(["{$entry} could not be read."]);
        }

        return $data;
    }

    private function checkManifest(): void
    {
        if (($this->manifest['format'] ?? null) !== ExportFormat::FORMAT) {
            throw new ImportException(['This is not a Press by C export file.']);
        }

        $version = $this->manifest['version'] ?? null;

        if (! is_int($version) || $version < 1) {
            throw new ImportException(['The export does not say which format version it uses.']);
        }

        if ($version > ExportFormat::VERSION_WITH_PRICING) {
            throw new ImportException(["This export was made by a newer version of Press by C (format {$version}). Update this website, then import it again."]);
        }
    }

    private function checkContent(): void
    {
        $slug = ['required', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'];
        $versioned = fn (string $group) => [
            "{$group}" => ['present', 'array', 'list'],
            "{$group}.*.id" => ['required', 'integer', 'min:1', 'distinct'],
            "{$group}.*.published" => ['nullable', 'array'],
            "{$group}.*.draft" => ['nullable', 'array', "required_without:{$group}.*.published"],
        ];

        $validator = Validator::make($this->content, [
            'settings' => ['present', 'array'],
            'settings.*.value' => ['nullable', 'string', 'max:2000'],
            'settings.*.type' => ['required', Rule::in(['string', 'boolean'])],
            'categories' => ['present', 'array', 'list'],
            'categories.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'categories.*.name' => ['required', 'string', 'max:120'],
            'categories.*.slug' => $slug,
            'categories.*.description' => ['nullable', 'string', 'max:2000'],
            'categories.*.seo' => ['nullable', 'array'],
            'tags' => ['present', 'array', 'list'],
            'tags.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'tags.*.name' => ['required', 'string', 'max:120'],
            'tags.*.slug' => $slug,
            'tags.*.description' => ['nullable', 'string', 'max:2000'],
            'tags.*.seo' => ['nullable', 'array'],
            'media' => ['present', 'array', 'list'],
            'media.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'media.*.filename' => ['required', 'string', 'max:255'],
            'media.*.alt_text' => ['nullable', 'string', 'max:1000'],
            'media.*.caption' => ['nullable', 'string', 'max:2000'],
            'media.*.visibility' => ['required', Rule::in(['public', 'private'])],
            'media.*.awaits_approval' => ['sometimes', 'boolean'],
            'media.*.checksum' => ['nullable', 'string', 'size:64'],
            'media.*.file' => ['nullable', 'string', 'regex:'.ExportFormat::ENTRY_PATTERN],
            'forms' => ['present', 'array', 'list'],
            'forms.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'forms.*.name' => ['required', 'string', 'max:120'],
            'forms.*.kind' => ['required', Rule::in(array_keys(Form::KINDS))],
            'forms.*.fields' => ['required', 'array'],
            'forms.*.submit_label' => ['nullable', 'string', 'max:40'],
            'forms.*.success_message' => ['nullable', 'string', 'max:500'],
            'forms.*.is_enabled' => ['boolean'],
            'forms.*.use_captcha' => ['boolean'],
            'forms.*.retention_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            ...$versioned('sections'),
            'sections.*.name' => ['required', 'string', 'max:120'],
            'sections.*.description' => ['nullable', 'string', 'max:500'],
            ...$versioned('posts'),
            'posts.*.archived' => ['boolean'],
            'posts.*.comments_enabled' => ['sometimes', 'boolean'],
            'comments' => ['sometimes', 'array', 'list'],
            'comments.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'comments.*.post_id' => ['required', 'integer', 'min:1'],
            'comments.*.parent_id' => ['nullable', 'integer', 'min:1'],
            'comments.*.author_name' => ['required', 'string', 'max:80'],
            'comments.*.body' => ['required', 'string', 'max:'.Comments::MAX_LENGTH],
            'comments.*.status' => ['required', Rule::in([CommentStatus::Approved->value, CommentStatus::Pending->value])],
            'comments.*.created_at' => ['nullable', 'date'],
            'linked' => ['sometimes', 'array:page,post,category,entry'],
            'linked.*' => ['array', 'list'],
            'linked.*.*.id' => ['required', 'integer', 'min:1'],
            'linked.*.*.slug' => ['required', 'string', 'max:255'],
            'linked.entry.*.collection' => ['required', 'string', 'max:40'],
            'app_roles' => ['sometimes', 'array', 'list', 'max:200'],
            'app_roles.*.key' => ['required', 'string', 'distinct', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
            'app_roles.*.name' => ['required', 'string', 'max:80'],
            'app_roles.*.description' => ['nullable', 'string', 'max:255'],
            'app_roles.*.joinable' => ['required', 'boolean'],
            ...$versioned('pages'),
            'pages.*.archived' => ['boolean'],
            'collections' => ['sometimes', 'array', 'list'],
            'collections.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'collections.*.key' => ['required', 'string', 'distinct', 'regex:'.EntryFields::KEY_PATTERN],
            'collections.*.name' => ['required', 'string', 'max:80'],
            'collections.*.singular' => ['required', 'string', 'max:80'],
            'collections.*.description' => ['nullable', 'string', 'max:255'],
            'collections.*.path' => ['nullable', 'string', 'max:120'],
            'collections.*.layout_section_id' => ['nullable', 'integer', 'min:1'],
            'collections.*.fields' => ['present', 'array', 'list'],
            'collections.*.kind' => ['sometimes', Rule::in([ContentCollection::KIND_CONTENT, ContentCollection::KIND_RECORD])],
            'collections.*.app' => ['sometimes', 'array'],
            'automations' => ['sometimes', 'array', 'list', 'max:'.Automations::MAX],
            'automations.*.key' => ['required', 'string', 'distinct', 'regex:/^[0-9a-z]{26}$/i'],
            'automations.*.name' => ['required', 'string', 'max:120'],
            'automations.*.collection' => ['required', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'automations.*.definition' => ['required', 'array:trigger,conditions,actions'],
            'automations.*.definition.actions' => ['required', 'array', 'list'],
            'automations.*.definition.actions.*' => ['array'],
            ...(isset($this->content['entries']) ? $versioned('entries') : []),
            'entries.*.collection_id' => ['required', 'integer', 'min:1'],
            'entries.*.archived' => ['boolean'],
            'theme_presets' => ['present', 'array', 'list'],
            'theme_presets.*.name' => ['required', 'string', 'max:60'],
            'theme_presets.*.theme' => ['required', 'array'],
            ...PlanTransfer::rules(),
            'design' => ['present', 'array'],
            'design.published' => ['nullable', 'array'],
            'design.draft' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            throw new ImportException(array_map(
                fn (string $message) => 'The export is not valid: '.$message,
                array_slice($validator->errors()->all(), 0, 10),
            ));
        }

        foreach (['pages', 'posts', 'entries'] as $group) {
            foreach ($this->content[$group] ?? [] as $index => $item) {
                $snapshot = $item['published'] ?? $item['draft'];

                if (! is_string($snapshot['slug'] ?? null) || ! is_string($snapshot['title'] ?? null)) {
                    throw new ImportException(["The export is not valid: {$group}.{$index} has no title or address."]);
                }
            }
        }
    }
}
