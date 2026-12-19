<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\User;
use App\Services\Apps\AccessRules;
use App\Services\Apps\FormTokens;
use App\Services\Apps\MemberEntries;
use App\Services\Apps\MemberFields;
use App\Services\Apps\RecordQuery;
use App\Services\Apps\Records;
use App\Services\Content\ContentPublisher;
use App\Services\Content\Exceptions\ContentConflictException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * What members send from the website's app: something new or changed, a
 * move to another status, or a deletion. The services decide what is
 * allowed; a page or a form never does.
 */
class AppDataController extends Controller
{
    public function __construct(
        private readonly Records $records,
        private readonly RecordQuery $query,
        private readonly MemberEntries $entries,
        private readonly AccessRules $access,
    ) {}

    public function save(Request $request, FormTokens $tokens, MemberFields $fields): RedirectResponse
    {
        $form = $tokens->open($request->input('token'));
        $user = $request->user();

        if ($form['user'] !== $user?->getKey()) {
            // Signed out, or somebody else signed in, since the form was opened.
            return $user === null ? $this->askToSignIn() : throw ValidationException::withMessages(['form' => __('You signed in with another account. Reload the page and try again.')]);
        }

        $collection = $this->collection($form['collection']);
        // Made when it is over: with() is in the session at once, and would also thank for a refused form.
        $done = fn () => back()->with('app_notice', ['block' => $form['block'], 'message' => $form['message'] ?: $this->thanks($collection, $form['item'] === null)]);

        if ($this->access->isGuest($user)) {
            if ($tokens->spam($form, $request)) {
                return $done();
            }

            $tokens->checkCaptcha($request);
        }

        $item = $form['item'] === null ? null : $this->item($collection, $user, (int) $form['item']);

        $tokens->once($form, $request, fn () => $this->conflicts(fn () => $collection->holdsRecords()
            ? $this->saveRecord($request, $fields, $collection, $item instanceof AppRecord ? $item : null, $form)
            : $this->saveEntry($request, $fields, $collection, $item instanceof Entry ? $item : null, $form)));

        return $form['next'] === null ? $done() : redirect()->to($form['next'])->with('app_notice', ['block' => null, 'message' => $form['message'] ?: $this->thanks($collection, true)]);
    }

    public function move(Request $request, string $collection, int $item): RedirectResponse
    {
        if ($request->user() === null) {
            return $this->askToSignIn();
        }

        $input = $request->validate(['move' => ['required', 'string', 'max:40'], 'lock_version' => ['required', 'integer']]);
        $record = $this->item($this->collection($collection), $request->user(), $item);
        abort_unless($record instanceof AppRecord, 404);

        $this->conflicts(fn () => $this->records->move($request->user(), $record, $input['move'], (int) $input['lock_version']));

        return back()->with('app_notice', ['block' => null, 'message' => __('Status changed.')]);
    }

    public function delete(Request $request, string $collection, int $item, ContentPublisher $publisher): RedirectResponse
    {
        if ($request->user() === null) {
            return $this->askToSignIn();
        }

        $model = $this->collection($collection);
        $found = $this->item($model, $request->user(), $item);

        $found instanceof AppRecord
            ? $this->records->delete($request->user(), $found)
            : $publisher->withdraw($request->user(), $found);

        // Back to the page it was opened on, without it.
        $previous = url()->previousPath();
        parse_str((string) parse_url(url()->previous(), PHP_URL_QUERY), $query);
        unset($query[$model->key]);

        return redirect()->to($previous.($query === [] ? '' : '?'.http_build_query($query)))->with('app_notice', ['block' => null, 'message' => __('Deleted.')]);
    }

    /**
     * Sign in and come back to the page the link was on.
     */
    public function signIn(Request $request): RedirectResponse
    {
        $to = $request->query('to');

        if (is_string($to) && preg_match('#^/(?![/\\\\])[^\s\\\\]{0,500}$#', $to) === 1) {
            $request->session()->put('url.intended', url($to));
        }

        return redirect()->route('login');
    }

    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $form
     */
    private function saveRecord(Request $request, MemberFields $fields, ContentCollection $collection, ?AppRecord $record, array $form): void
    {
        $user = $request->user();
        $writable = $this->records->writable($user, $collection, $record);
        // The form asked for these. What the person may not fill in (any more) is left out rather than refused.
        $asked = array_intersect_key($writable, array_flip($form['fields']));
        $values = $fields->values($asked, $this->input($request), $this->removed($request), (array) $record?->values);
        $values += array_intersect_key($form['presets'], $writable);
        $uploads = $this->uploads($request, $asked);

        $record === null
            ? $this->records->create($user, $collection, $values, $uploads, given: $form['presets'])
            : $this->records->update($user, $record, $values, $uploads, (int) $form['lock']);
    }

    /**
     * @param  array<string, mixed>  $form
     */
    private function saveEntry(Request $request, MemberFields $fields, ContentCollection $collection, ?Entry $entry, array $form): void
    {
        $builtIn = MemberFields::builtIn($collection);
        $asked = array_intersect_key($builtIn + $collection->publicFields(), array_flip($form['fields']));
        $current = (array) $entry?->draftVersion?->content;
        $previous = (array) ($current['values'] ?? []) + ['image' => $current['featured_image_id'] ?? null];
        $values = $fields->values($asked, $this->input($request), $this->removed($request), $previous);

        $this->entries->submit(
            $request->user() ?? abort(403), $collection, $entry,
            array_intersect_key($values, $builtIn),
            array_diff_key($values, $builtIn) + array_intersect_key($form['presets'], $collection->publicFields()),
            $this->uploads($request, $asked), (int) $form['lock'], $form['presets'],
        );
    }

    private function collection(string $key): ContentCollection
    {
        return ContentCollection::query()->with('schema')->where('key', $key)->firstOrFail();
    }

    /**
     * An item the person may see. Anything else does not exist for them.
     */
    private function item(ContentCollection $collection, ?User $user, int $id): AppRecord|Entry
    {
        if ($collection->holdsRecords()) {
            return $this->query->find($collection, $user, $id) ?? abort(404);
        }

        $entry = $collection->entries()->find($id)?->setRelation('collection', $collection);

        if ($entry === null || ! ($this->access->allowsEntry($user, $entry, 'update') || $this->access->allowsEntry($user, $entry, 'delete'))) {
            abort(404);
        }

        return $entry;
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        $values = $request->input('values');

        return is_array($values) ? $values : [];
    }

    /**
     * @return list<string>
     */
    private function removed(Request $request): array
    {
        return array_values(array_filter((array) $request->input('removed'), is_string(...)));
    }

    /**
     * @param  array<string, array<string, mixed>>  $asked
     * @return array<string, UploadedFile>
     */
    private function uploads(Request $request, array $asked): array
    {
        $uploads = [];

        foreach ($asked as $key => $field) {
            $file = in_array($field['type'], ['image', 'file'], true) ? $request->file("values.{$key}") : null;

            if ($file instanceof UploadedFile) {
                $uploads[$key] = $file;
            }
        }

        return $uploads;
    }

    /**
     * @param  callable(): mixed  $change
     */
    private function conflicts(callable $change): void
    {
        try {
            $change();
        } catch (ContentConflictException) {
            throw ValidationException::withMessages(['conflict' => __('Somebody else changed this in the meantime, so nothing was saved. Copy what you wrote, then reload the page to see the latest version.')]);
        }
    }

    private function askToSignIn(): RedirectResponse
    {
        return redirect()->guest(route('login'))->with('status', __('You were signed out. Sign in to continue.'));
    }

    private function thanks(ContentCollection $collection, bool $new): string
    {
        return match (true) {
            ! $collection->holdsRecords() => __('Thank you. It goes on the website once it is approved.'),
            $new => __('Thank you. It has been sent.'),
            default => __('Changes saved.'),
        };
    }
}
