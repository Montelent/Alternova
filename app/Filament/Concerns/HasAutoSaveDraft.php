<?php

namespace App\Filament\Concerns;

use App\Models\AdminDraft;
use App\Support\DemoMode;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Schema;

/**
 * Offline-first backup for Filament create/edit forms.
 *
 * Browser backups are only written when the form differs from its initial
 * persisted state. Server backups are reserved for unfinished create forms;
 * editing an existing record must never create a "continue draft" entry.
 */
trait HasAutoSaveDraft
{
    public bool $autoSaveDidRestore = false;

    /**
     * Set after a create has completed so a late autosave request cannot
     * recreate the just-cleared create draft.
     */
    public bool $autoSaveDraftCompleted = false;

    public function getAutoSaveResourceKey(): string
    {
        return class_basename(static::getResource());
    }

    public function getAutoSaveConfig(): array
    {
        $recordId = $this->record?->exists ? $this->record->getKey() : null;
        $userId = (int) (auth()->id() ?? 0);

        return [
            'key' => sprintf(
                'alternova_draft:u%d:%s:%s',
                $userId,
                $this->getAutoSaveResourceKey(),
                $recordId !== null ? (string) $recordId : 'new'
            ),
            'resource' => $this->getAutoSaveResourceKey(),
            'recordId' => $recordId,
            'userId' => $userId,
            'localMs' => 2500,
            'serverMs' => 60000,
            'enabled' => true,
            'demo' => DemoMode::enabled(),
            'resume' => request()->boolean('resume'),
            'isCreate' => $recordId === null,
        ];
    }

    /**
     * Raw form data without validation (Filament public $data on Create/Edit pages).
     *
     * @return array<string, mixed>
     */
    protected function getFormDataRaw(): array
    {
        if (property_exists($this, 'data') && is_array($this->data)) {
            return $this->data;
        }

        try {
            return $this->form->getRawState();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function draftHasMeaningfulContent(array $data): bool
    {
        $keys = [
            'name', 'title', 'slug', 'description', 'repo_url', 'website_url',
            'intro_html', 'body_html', 'body', 'content', 'meta_title',
            'meta_description', 'focus_keyword', 'target_audience',
        ];

        foreach ($keys as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            $value = $data[$key];
            if (is_string($value) && trim(strip_tags($value)) !== '') {
                return true;
            }
        }

        foreach ($data as $value) {
            if (is_string($value) && mb_strlen(trim(strip_tags($value))) >= 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAutoSaveSnapshot(): array
    {
        return $this->sanitizeDraftPayload($this->getFormDataRaw());
    }

    /**
     * Persist only unfinished create forms. Existing records are backed up in
     * the browser only, and can never be exposed as an unfinished create draft.
     *
     * @param  array<string, mixed>  $data
     */
    public function persistAutoSaveDraft(array $data = []): void
    {
        if (
            DemoMode::enabled()
            || $this->autoSaveDraftCompleted
            || $this->record?->exists
        ) {
            return;
        }

        if (! Schema::hasTable('admin_drafts')) {
            return;
        }

        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        $payload = $this->sanitizeDraftPayload(
            $data !== [] ? $data : $this->getFormDataRaw()
        );

        if (
            ! $this->draftHasMeaningfulContent($payload)
            || AdminDraft::payloadMatchesExistingRecord($this->getAutoSaveResourceKey(), $payload)
        ) {
            $this->discardAutoSaveDraft();

            return;
        }

        $encoded = json_encode($payload);
        if (is_string($encoded) && strlen($encoded) > 200_000) {
            $payload = $this->truncateDraftPayload($payload);
        }

        AdminDraft::query()->updateOrCreate(
            [
                'user_id' => $userId,
                'resource' => $this->getAutoSaveResourceKey(),
                'record_id' => 0,
            ],
            [
                'payload' => $payload,
            ]
        );
    }

    /**
     * Remove a create backup when the user clears/reverts the form.
     * This intentionally does not clear browser storage or reset form state.
     */
    public function discardAutoSaveDraft(): void
    {
        if ($this->record?->exists || ! Schema::hasTable('admin_drafts')) {
            return;
        }

        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        AdminDraft::query()
            ->where('user_id', $userId)
            ->where('resource', $this->getAutoSaveResourceKey())
            ->where('record_id', 0)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function restoreAutoSaveDraft(array $data, bool $notify = true): void
    {
        if ($this->autoSaveDidRestore) {
            return;
        }

        $payload = $this->sanitizeDraftPayload($data);

        if (! $this->draftHasMeaningfulContent($payload)) {
            return;
        }

        // Never use form->getState() here — it validates and surfaces required errors.
        $current = $this->getFormDataRaw();
        $merged = array_merge($current, $payload);

        foreach ($payload as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (is_array($value) && $value === []) {
                continue;
            }
            $merged[$key] = $value;
        }

        $this->form->fill($merged);
        $this->autoSaveDidRestore = true;

        if ($notify) {
            Notification::make()
                ->title('Form backup restored')
                ->body('Your previous unsaved work was loaded. Complete required fields, then Save.')
                ->success()
                ->send();
        }
    }

    public function loadServerDraftIfNeeded(bool $force = false): void
    {
        if ($this->autoSaveDidRestore || $this->record?->exists) {
            return;
        }

        if (! Schema::hasTable('admin_drafts')) {
            return;
        }

        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        // Server backups are create-only and expire after seven days.
        $draft = AdminDraft::query()
            ->where('user_id', $userId)
            ->where('resource', $this->getAutoSaveResourceKey())
            ->where('record_id', 0)
            ->where('updated_at', '>=', now()->subDays(7))
            ->latest('updated_at')
            ->first();

        if (! $draft || ! is_array($draft->payload)) {
            return;
        }

        if (! $this->draftHasMeaningfulContent($draft->payload)) {
            return;
        }

        if (AdminDraft::payloadMatchesExistingRecord($this->getAutoSaveResourceKey(), $draft->payload)) {
            $draft->delete();

            return;
        }

        $this->restoreAutoSaveDraft($draft->payload, notify: true);
    }

    /**
     * Clear a form backup after a successful save.
     *
     * Pass $created=true from afterCreate() so the record_id=0 create backup
     * is removed as well as any legacy record-scoped row. Edit saves only clear
     * their own record-scoped legacy row and do not delete a separate create draft.
     */
    public function clearAutoSaveDraft(bool $created = false): void
    {
        if (Schema::hasTable('admin_drafts')) {
            $userId = auth()->id();

            if ($userId) {
                $query = AdminDraft::query()
                    ->where('user_id', $userId)
                    ->where('resource', $this->getAutoSaveResourceKey());

                if ($this->record?->getKey()) {
                    (clone $query)->where('record_id', $this->record->getKey())->delete();
                }

                if ($created || ! $this->record?->exists) {
                    (clone $query)->where('record_id', 0)->delete();
                }
            }
        }

        if ($created) {
            $this->autoSaveDraftCompleted = true;
        }

        // The browser listener clears the active key (which may still be "new"
        // while the just-created record already has an ID).
        $this->dispatch('autosave-clear');

        $config = $this->getAutoSaveConfig();
        $this->js(
            'window.__alternovaAutosave&&window.__alternovaAutosave.clearKey('
            .json_encode($config['key'])
            .')'
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function sanitizeDraftPayload(array $data): array
    {
        $drop = [
            'logo', 'logo_path', 'cover', 'cover_path', 'image', 'screenshot',
            'og_image_upload', 'favicon', 'attachments', 'files',
        ];

        foreach ($drop as $key) {
            if (array_key_exists($key, $data) && is_array($data[$key])) {
                unset($data[$key]);
            }
        }

        unset($data['password'], $data['password_confirmation']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function truncateDraftPayload(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value) && strlen($value) > 20_000) {
                $data[$key] = mb_substr($value, 0, 20_000).'…';
            }
        }

        return $data;
    }

    /**
     * Livewire lifecycle hook. The old method name was not a Livewire hook,
     * so the JavaScript autosave initializer was never reliably invoked.
     */
    public function rendered($view, $html): void
    {
        $config = json_encode(
            $this->getAutoSaveConfig(),
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP
        );

        if (! is_string($config)) {
            return;
        }

        $this->js('window.__alternovaAutosave&&window.__alternovaAutosave.init('.$config.')');
    }
}
