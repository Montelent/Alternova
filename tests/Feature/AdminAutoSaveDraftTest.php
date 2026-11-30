<?php

namespace Tests\Feature;

use App\Filament\Resources\PageResource\Pages\CreatePage;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\AdminDraft;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminAutoSaveDraftTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::query()->create([
            'name' => 'Autosave Admin',
            'email' => 'autosave-admin@example.test',
            'password' => 'test-password',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    public function test_unfinished_create_forms_can_be_backed_up_and_successful_creation_clears_the_backup(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        $component = Livewire::test(CreatePage::class)
            ->call('persistAutoSaveDraft', [
                'title' => 'Unfinished page',
                'slug' => 'unfinished-page',
                'body_html' => '<p>Work in progress</p>',
            ]);

        $this->assertDatabaseHas('admin_drafts', [
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
        ]);

        $component->call('clearAutoSaveDraft', true);

        $this->assertDatabaseMissing('admin_drafts', [
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
        ]);
    }

    public function test_unfinished_create_draft_can_be_restored_and_discarded(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        AdminDraft::query()->create([
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
            'payload' => [
                'title' => 'Restored unfinished page',
                'slug' => 'restored-unfinished-page',
                'body_html' => '<p>Restored content</p>',
            ],
        ]);

        Livewire::test(CreatePage::class)
            ->call('loadServerDraftIfNeeded')
            ->assertSet('data.title', 'Restored unfinished page')
            ->call('discardAutoSaveDraft');

        $this->assertDatabaseMissing('admin_drafts', [
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
        ]);
    }

    public function test_editing_a_published_page_never_creates_a_server_create_draft(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        $page = Page::query()->create([
            'title' => 'Published page',
            'slug' => 'published-page',
            'template' => 'default',
            'body_html' => '<p>Published content</p>',
            'is_published' => true,
            'published_at' => now(),
        ]);

        Livewire::test(EditPage::class, ['record' => $page->slug])
            ->call('persistAutoSaveDraft', [
                'title' => 'Published page',
                'slug' => 'published-page',
                'body_html' => '<p>Changed content</p>',
            ]);

        $this->assertDatabaseMissing('admin_drafts', [
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
        ]);
    }

    public function test_edit_cleanup_does_not_delete_a_separate_unfinished_create_backup(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        $page = Page::query()->create([
            'title' => 'Another published page',
            'slug' => 'another-published-page',
            'template' => 'default',
            'body_html' => '<p>Published content</p>',
            'is_published' => true,
            'published_at' => now(),
        ]);

        AdminDraft::query()->create([
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
            'payload' => ['title' => 'Separate unfinished page'],
        ]);

        AdminDraft::query()->create([
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => $page->id,
            'payload' => ['title' => 'Legacy edit backup'],
        ]);

        Livewire::test(EditPage::class, ['record' => $page->slug])
            ->call('clearAutoSaveDraft');

        $this->assertDatabaseHas('admin_drafts', [
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
        ]);

        $this->assertDatabaseMissing('admin_drafts', [
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => $page->id,
        ]);
    }

    public function test_legacy_auto_draft_for_an_existing_published_page_is_removed(): void
    {
        $admin = $this->makeAdmin();

        Page::query()->create([
            'title' => 'Already published page',
            'slug' => 'already-published-page',
            'template' => 'default',
            'body_html' => '<p>Published content</p>',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $legacyDraft = AdminDraft::query()->create([
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
            'payload' => [
                'title' => 'Already published page',
                'slug' => 'already-published-page',
                'body_html' => '<p>Published content</p>',
            ],
        ]);

        $this->assertNull(AdminDraft::unfinishedCreateFor('PageResource', $admin->id));

        $this->assertDatabaseMissing('admin_drafts', [
            'id' => $legacyDraft->id,
        ]);
    }

    public function test_expired_server_create_backups_are_not_offered_for_continuation(): void
    {
        $admin = $this->makeAdmin();

        $draft = AdminDraft::query()->create([
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
            'payload' => ['title' => 'Old unfinished page'],
        ]);

        $draft->forceFill(['updated_at' => now()->subDays(8)])->saveQuietly();

        $this->assertNull(AdminDraft::unfinishedCreateFor('PageResource', $admin->id));
    }
    public function test_unsaved_local_changes_can_still_be_restored_while_editing_a_published_page(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        $page = Page::query()->create([
            'title' => 'Published page for recovery',
            'slug' => 'published-page-for-recovery',
            'template' => 'default',
            'body_html' => '<p>Saved content</p>',
            'is_published' => true,
            'published_at' => now(),
        ]);

        Livewire::test(EditPage::class, ['record' => $page->slug])
            ->call('restoreAutoSaveDraft', [
                'title' => 'Recovered unsaved title',
                'slug' => $page->slug,
                'body_html' => '<p>Recovered unsaved content</p>',
            ], false)
            ->assertSet('data.title', 'Recovered unsaved title');

        $this->assertSame('Published page for recovery', $page->fresh()->title);
        $this->assertTrue($page->fresh()->is_published);
        $this->assertDatabaseMissing('admin_drafts', [
            'user_id' => $admin->id,
            'resource' => 'PageResource',
            'record_id' => 0,
        ]);
    }

}
