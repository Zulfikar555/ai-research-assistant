<?php

namespace Tests\Feature;

use App\Models\ResearchProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ResearchProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login_for_project_pages(): void
    {
        $this->get(route('projects.index'))->assertRedirect(route('login'));
        $this->get(route('projects.create'))->assertRedirect(route('login'));
    }

    public function test_index_lists_only_projects_owned_by_authenticated_user(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $owned = ResearchProject::factory()->for($owner)->create(['title' => 'Riset saya']);
        ResearchProject::factory()->for($other)->create(['title' => 'Riset privat orang lain']);

        $this->actingAs($owner)
            ->get(route('projects.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Index')
                ->has('projects.data', 1)
                ->where('projects.data.0.id', $owned->id)
                ->where('projects.data.0.title', 'Riset saya')
            );
    }

    public function test_owner_can_create_project_and_user_id_is_assigned_server_side(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($owner)
            ->from(route('projects.create'))
            ->post(route('projects.store'), [
                'title' => 'Dampak pembelajaran digital',
                'description' => 'Studi literatur untuk tesis.',
                'status' => 'active',
                'user_id' => $other->id,
            ])
            ->assertRedirect(route('projects.index'));

        $this->assertDatabaseHas('research_projects', [
            'user_id' => $owner->id,
            'title' => 'Dampak pembelajaran digital',
            'description' => 'Studi literatur untuk tesis.',
            'status' => 'active',
        ]);
        $this->assertDatabaseMissing('research_projects', [
            'user_id' => $other->id,
            'title' => 'Dampak pembelajaran digital',
        ]);
    }

    public function test_project_creation_validates_required_title_and_allowed_status(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('projects.store'), [
                'title' => '',
                'description' => ['unexpected'],
                'status' => 'anything',
            ])
            ->assertSessionHasErrors(['title', 'description', 'status']);

        $this->assertDatabaseCount('research_projects', 0);
    }

    public function test_owner_can_view_edit_update_and_delete_a_project(): void
    {
        $owner = User::factory()->create();
        $project = ResearchProject::factory()->for($owner)->create([
            'title' => 'Topik lama',
            'description' => 'Deskripsi lama',
        ]);

        $this->actingAs($owner)
            ->get(route('projects.show', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Show')
                ->where('project.id', $project->id)
                ->where('project.title', 'Topik lama')
            );

        $this->get(route('projects.edit', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Edit')
                ->where('project.id', $project->id)
            );

        $this->put(route('projects.update', $project), [
            'title' => 'Topik baru',
            'description' => 'Deskripsi diperbarui',
            'status' => 'archived',
        ])->assertRedirect(route('projects.show', $project));

        $this->assertDatabaseHas('research_projects', [
            'id' => $project->id,
            'user_id' => $owner->id,
            'title' => 'Topik baru',
            'description' => 'Deskripsi diperbarui',
            'status' => 'archived',
        ]);

        $this->delete(route('projects.destroy', $project))
            ->assertRedirect(route('projects.index'));

        $this->assertDatabaseMissing('research_projects', ['id' => $project->id]);
    }

    public function test_user_cannot_view_edit_update_or_delete_another_users_project(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = ResearchProject::factory()->for($owner)->create(['title' => 'Privat']);

        $this->actingAs($intruder)
            ->get(route('projects.show', $project))->assertNotFound();
        $this->get(route('projects.edit', $project))->assertNotFound();
        $this->put(route('projects.update', $project), [
            'title' => 'Diubah orang lain',
            'description' => 'Tidak boleh',
            'status' => 'archived',
        ])->assertNotFound();
        $this->delete(route('projects.destroy', $project))->assertNotFound();

        $this->assertDatabaseHas('research_projects', [
            'id' => $project->id,
            'user_id' => $owner->id,
            'title' => 'Privat',
        ]);
    }
}
