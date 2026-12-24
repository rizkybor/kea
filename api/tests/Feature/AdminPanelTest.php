<?php

namespace Tests\Feature;

use App\Modules\Identity\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use BuildsCatalog, RefreshDatabase;

    public function test_admin_can_open_every_resource_page(): void
    {
        $program = $this->program();
        $this->cohort($program);
        $this->actingAs($this->user(Role::Admin));

        $paths = ['', 'categories', 'programs', 'programs/create', "programs/{$program->slug}/edit", 'cohorts', 'cohorts/create', 'vouchers',
            'orders', 'enrollments', 'submissions', 'companies', 'job-postings', 'job-postings/create', 'job-applications', 'live-sessions', 'refund-requests', 'certificates', 'testimonials', 'users', 'users/create'];

        foreach ($paths as $path) {
            $this->get("/admin/{$path}")->assertOk();
        }
    }

    public function test_finance_cannot_manage_users_or_grant_itself_a_role(): void
    {
        $finance = $this->user(Role::Finance);
        $this->actingAs($finance);

        $this->get('/admin/users')->assertForbidden();
        $this->get("/admin/users/{$finance->id}/edit")->assertForbidden();
        $this->get('/admin/users/create')->assertForbidden();
    }

    public function test_finance_only_sees_transaction_resources(): void
    {
        $this->actingAs($this->user(Role::Finance));

        foreach (['', 'orders', 'vouchers', 'refund-requests', 'enrollments'] as $path) {
            $this->get("/admin/{$path}")->assertOk();
        }

        foreach (['programs', 'cohorts', 'job-postings', 'certificates'] as $path) {
            $this->get("/admin/{$path}")->assertForbidden();
        }
    }

    public function test_program_manager_only_sees_academic_and_career_resources(): void
    {
        $program = $this->program();
        $this->actingAs($this->user(Role::ProgramManager));

        foreach (['', 'programs', "programs/{$program->slug}/edit", 'cohorts', 'enrollments', 'submissions', 'job-postings', 'job-applications'] as $path) {
            $this->get("/admin/{$path}")->assertOk();
        }

        foreach (['users', 'orders', 'vouchers', 'refund-requests'] as $path) {
            $this->get("/admin/{$path}")->assertForbidden();
        }
    }

    public function test_learner_cannot_access_admin_panel(): void
    {
        $this->actingAs($this->user());

        $this->get('/admin')->assertForbidden();
    }
}
