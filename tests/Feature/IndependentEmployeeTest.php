<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Services\Dashboard\Crud\AttendanceService;
use App\Services\Dashboard\Employee\EmployeeLaborSummaryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class IndependentEmployeeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'personnel_test',
            'database.connections.personnel_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'cache.default' => 'array',
        ]);
        Http::preventStrayRequests();
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
        });
        Schema::create('identities', fn (Blueprint $table) => $table->id());
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone')->nullable();
            $table->unsignedBigInteger('identity_id')->nullable();
            $table->string('document_number')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('store_user', function (Blueprint $table) {
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
        });
        (require database_path('migrations/2025_11_03_071340_create_permission_tables.php'))->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['master', 'ceo', 'sales'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'api']);
        }
        (require database_path('migrations/0001_03_01_000140_create_employees_table.php'))->up();
        (require database_path('migrations/2026_03_14_161143_create_attendances_table.php'))->up();
        (require database_path('migrations/2026_05_14_132534_create_employee_schedules_table.php'))->up();
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('direction');
            $table->string('comment')->nullable();
            $table->date('date');
            $table->unsignedBigInteger('gateway_id')->nullable();
            $table->morphs('paymentable');
            $table->timestamps();
        });
        Schema::create('gateways', fn (Blueprint $table) => $table->id());
        Schema::create('images', function (Blueprint $table) {
            $table->id();
            $table->morphs('imageable');
            $table->string('name')->nullable();
            $table->string('large')->nullable();
            $table->string('thumbnail')->nullable();
            $table->string('medium')->nullable();
            $table->timestamps();
        });
        DB::table('stores')->insert([
            ['id' => 1, 'name' => 'Sorelle', 'slug' => 'sorelle'],
            ['id' => 2, 'name' => 'Other', 'slug' => 'other'],
        ]);
        $user = User::unguarded(fn () => User::create([
            'name' => 'Original name',
            'email' => 'old@example.test',
            'phone' => '999999999',
            'document_number' => '12345678',
            'password' => 'Original-password1',
        ]));
        $user->assignRole('ceo');
        $user->stores()->attach(1);
        DB::table('employees')->insert([
            'id' => 3, 'user_id' => $user->id, 'salary' => 1500, 'type' => 'fulltime',
            'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00',
        ]);
        DB::table('attendances')->insert([
            'store_id' => 1, 'employee_id' => 3, 'date' => '2026-11-02', 'check_in' => '09:00:00', 'check_out' => '19:00:00',
        ]);
        (require database_path('migrations/2026_11_06_170000_make_employees_independent_from_users.php'))->up();
        (require database_path('migrations/2026_11_07_010000_require_employee_user_accounts.php'))->up();
        (require database_path('migrations/2026_11_07_020000_remove_duplicate_employee_identity_fields.php'))->up();
        (require database_path('migrations/2026_11_07_030000_keep_only_work_fields_on_employees.php'))->up();
        (require database_path('migrations/2026_11_07_040000_restore_employee_work_status.php'))->up();
        (require database_path('migrations/2026_11_14_190000_add_work_type_to_attendances.php'))->up();
        (require database_path('migrations/2026_11_14_200000_add_break_skipped_to_attendances.php'))->up();
        (require database_path('migrations/2026_11_14_210000_add_payroll_uses_attendance_to_employees.php'))->up();
        (require database_path('migrations/2026_11_15_100000_add_absence_justification_to_attendances.php'))->up();
        $this->actingAs($user->fresh(), 'api');
    }

    protected function tearDown(): void
    {
        DB::purge('personnel_test');
        parent::tearDown();
    }

    public function test_backfill_preserves_identity_links_and_account_deletion_is_restricted(): void
    {
        $employee = Employee::findOrFail(3);
        $this->assertSame('Original name', $employee->name);
        $this->assertSame('12345678', $employee->document_number);
        $this->assertSame(['ceo'], $employee->roles);
        $this->assertSame('1', $employee->biometric_code);
        $this->assertSame(1, $employee->attendances()->count());
        $this->assertFalse(Schema::hasColumn('employees', 'name'));
        $this->assertFalse(Schema::hasColumn('employees', 'email'));
        $this->assertTrue(Schema::hasColumn('employees', 'status'));
        foreach (['phone', 'identity_id', 'document_number', 'roles'] as $field) {
            $this->assertFalse(Schema::hasColumn('employees', $field));
        }
        try {
            DB::table('users')->where('id', $employee->user_id)->delete();
            $this->fail('An employee account cannot be deleted while associated.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertNotNull($employee->fresh()->user_id);
        }
        $this->assertSame('Original name', $employee->fresh()->name);
        $this->assertDatabaseHas('attendances', ['employee_id' => 3]);
    }

    public function test_employee_account_is_created_with_roles_and_existing_password_is_preserved_on_edit(): void
    {
        $response = $this->postJson('/api/v1/sorelle/dashboard/employees', [
            'name' => 'Independent person', 'roles' => ['sales'], 'email' => 'staff@example.test',
            'password' => 'Employee-password1', 'password_confirmation' => 'Employee-password1',
        ])->assertCreated()->assertJsonPath('data.name', 'Independent person')->assertJsonPath('data.account.email', 'staff@example.test');
        $id = $response->json('data.id');
        $this->assertDatabaseCount('users', 2);
        $createdUser = User::findOrFail($response->json('data.user_id'));
        $this->assertTrue(Hash::check('Employee-password1', $createdUser->password));
        $this->assertTrue($createdUser->hasRole('sales'));
        $this->assertTrue($createdUser->stores()->whereKey(1)->exists());
        $this->assertTrue(Auth::guard('web')->validate(['email' => 'staff@example.test', 'password' => 'Employee-password1', 'status' => 1]));
        $this->assertStringNotContainsString('Employee-password1', $response->getContent());
        $passwordHash = $createdUser->password;
        $this->putJson('/api/v1/sorelle/dashboard/employees/'.$id, ['name' => 'Changed person', 'biometric_code' => '0'])->assertOk();
        $this->assertDatabaseHas('employees', ['id' => $id, 'biometric_code' => '0']);
        $this->assertSame($passwordHash, $createdUser->fresh()->password);
        $this->putJson('/api/v1/sorelle/dashboard/employees/3', ['name' => 'New employee name', 'email' => 'new@example.test', 'roles' => ['sales']])->assertOk();
        $this->assertDatabaseHas('users', ['id' => 1, 'name' => 'New employee name', 'email' => 'new@example.test']);
        $this->assertTrue(User::find(1)->hasRole('sales'));
        $this->getJson('/api/v1/sorelle/dashboard/employees')->assertOk()->assertJsonMissingPath('data.0.user');
        $this->postJson('/api/v1/sorelle/dashboard/employees/search', ['search' => 'New employee'])->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_manual_remote_attendance_uses_the_selected_day_schedule_without_punches_or_deductions(): void
    {
        Employee::findOrFail(3)->schedules()->create(['store_id' => 1, 'day_of_week' => 2, 'work_type' => 'onsite', 'start_time' => '09:00:00', 'end_time' => '18:00:00']);
        $response = $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => 3, 'date' => '2026-11-03', 'work_type' => 'home_office',
            'check_in' => '12:00', 'check_out' => '13:00', 'comment' => 'Remoto autorizado',
        ])->assertOk()->assertJsonPath('data.work_type', 'home_office')->assertJsonPath('data.missing_text', 'REMOTO')
            ->assertJsonPath('data.check_in', null)->assertJsonPath('data.check_out', null)
            ->assertJsonPath('data.paid_minutes', 480)->assertJsonPath('data.break_minutes', 60)->assertJsonPath('data.missing', false)->assertJsonPath('data.incomplete', false)->assertJsonPath('data.is_late', false);
        $this->assertEquals(0, $response->json('data.salary_extra'));
        $this->assertDatabaseHas('attendances', ['id' => $response->json('data.id'), 'work_type' => 'home_office', 'check_in' => null, 'check_out' => null]);
        $this->assertSame('onsite', Employee::find(3)->schedules()->first()->work_type);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-06 12:00', 'America/Lima'));
        try {
            $this->getJson('/api/v1/sorelle/dashboard/employees/3/labor-summary')->assertOk()->assertJsonPath('data.periods.0.remote_days', 1);
        } finally {
            CarbonImmutable::setTestNow();
        }
        $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', ['start_date' => '2026-11-03', 'end_date' => '2026-11-03'])
            ->assertOk()->assertJsonPath('data.0.work_type', 'home_office')->assertJsonPath('data.0.incomplete', false);
        $id = $response->json('data.id');
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['work_type' => 'onsite', 'check_in' => '09:00', 'check_out' => '18:00'])
            ->assertOk()->assertJsonPath('data.work_type', 'onsite')->assertJsonPath('data.check_in', '09:00:00')->assertJsonPath('data.paid_minutes', 480);
    }

    public function test_remote_custom_hours_are_paid_preserved_and_can_return_to_schedule(): void
    {
        $employee = Employee::findOrFail(3);
        $employee->update(['salary' => 1650]);
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 2, 'work_type' => 'home_office', 'start_time' => '10:00:00', 'end_time' => '19:00:00']);
        $input = ['employee_id' => 3, 'date' => '2026-11-03', 'work_type' => 'home_office', 'remote_hours_custom' => true];
        $this->postJson('/api/v1/sorelle/dashboard/attendances', $input)->assertUnprocessable()->assertJsonValidationErrors(['check_in', 'check_out']);
        $response = $this->postJson('/api/v1/sorelle/dashboard/attendances', [...$input, 'check_in' => '10:00', 'check_out' => '20:00'])
            ->assertOk()->assertJsonPath('data.remote_hours_custom', true)->assertJsonPath('data.paid_minutes', 540)
            ->assertJsonPath('data.check_out', '20:00:00')->assertJsonPath('data.work_type', 'home_office');
        $this->assertEquals(6.88, $response->json('data.salary_extra'));
        $id = $response->json('data.id');
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['comment' => 'Horas autorizadas'])
            ->assertOk()->assertJsonPath('data.paid_minutes', 540)->assertJsonPath('data.remote_hours_custom', true);
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['break_skipped' => true])
            ->assertOk()->assertJsonPath('data.paid_minutes', 600);
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['remote_hours_custom' => false, 'break_skipped' => false])
            ->assertOk()->assertJsonPath('data.paid_minutes', 480)->assertJsonPath('data.check_in', null)->assertJsonPath('data.check_out', null);
    }

    public function test_remote_requires_a_working_schedule_and_can_replace_existing_physical_punches(): void
    {
        $employee = Employee::findOrFail(3);
        $employee->update(['work_time_start' => null, 'work_time_end' => null]);
        $this->postJson('/api/v1/sorelle/dashboard/attendances', ['employee_id' => 3, 'date' => '2026-11-03', 'work_type' => 'home_office'])
            ->assertUnprocessable()->assertJsonValidationErrors('work_type');
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 2, 'work_type' => 'rest', 'start_time' => '09:00:00', 'end_time' => '18:00:00']);
        $this->postJson('/api/v1/sorelle/dashboard/attendances', ['employee_id' => 3, 'date' => '2026-11-03', 'work_type' => 'home_office'])
            ->assertUnprocessable()->assertJsonValidationErrors('work_type');
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 1, 'work_type' => 'onsite', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
        $id = $employee->attendances()->first()->id;
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['work_type' => 'home_office'])
            ->assertOk()->assertJsonPath('data.paid_minutes', 420)->assertJsonPath('data.check_in', null)->assertJsonPath('data.check_out', null);
        $this->assertDatabaseMissing('attendances', ['employee_id' => 3, 'date' => '2026-11-03']);
    }

    public function test_part_time_remote_days_receive_four_hours_without_lunch_or_salary_deductions(): void
    {
        $employee = Employee::findOrFail(3);
        $employee->update(['type' => 'partime', 'salary' => 1200]);
        // Legacy schedules may span only three hours. A regular remote day credits the full part-time shift.
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 2, 'work_type' => 'home_office', 'start_time' => '09:00:00', 'end_time' => '12:00:00']);
        $row = app(AttendanceService::class)->describe($employee->fresh(), null, '2026-11-03');
        $this->assertSame(240, $row['paid_minutes']); $this->assertSame(0, $row['break_minutes']);
        $this->assertSame(240, $row['expected_minutes']); $this->assertEquals(20, $row['salary_neto']);
        $this->assertEquals(0, $row['salary_extra']);
        $response = $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => 3, 'date' => '2026-11-03', 'work_type' => 'home_office',
        ])->assertOk()->assertJsonPath('data.paid_minutes', 240)->assertJsonPath('data.break_minutes', 0);
        $id = $response->json('data.id');
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['break_skipped' => true])
            ->assertOk()->assertJsonPath('data.paid_minutes', 240)->assertJsonPath('data.break_minutes', 0);
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, [
            'remote_hours_custom' => true, 'check_in' => '09:00', 'check_out' => '13:00',
        ])->assertOk()->assertJsonPath('data.paid_minutes', 240)->assertJsonPath('data.salary_neto', 20);
        $short = $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['check_out' => '11:00'])
            ->assertOk()->assertJsonPath('data.paid_minutes', 120)->assertJsonPath('data.salary_neto', 10);
        $this->assertEquals(-10, $short->json('data.salary_extra'));
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['work_type' => 'onsite', 'check_in' => '09:00', 'check_out' => '13:00'])
            ->assertOk()->assertJsonPath('data.paid_minutes', 240)->assertJsonPath('data.break_minutes', 0)->assertJsonPath('data.salary_neto', 20);
    }

    public function test_labor_summary_identifies_sellers_and_calendar_month_end_for_the_combined_payment(): void
    {
        Employee::findOrFail(3)->user->assignRole('sales');
        try {
            foreach (['2026-11-29' => false, '2026-11-30' => true, '2026-12-01' => false, '2024-02-29' => true] as $date => $monthEnd) {
                CarbonImmutable::setTestNow(CarbonImmutable::parse($date.' 12:00', 'America/Lima'));
                $response = $this->getJson('/api/v1/sorelle/dashboard/employees/3/labor-summary')->assertOk()
                    ->assertJsonPath('data.is_month_end', $monthEnd)->assertJsonPath('data.as_of', $date);
                $this->assertContains('sales', $response->json('data.employee.roles'));
            }
        } finally { CarbonImmutable::setTestNow(); }
    }

    public function test_part_time_payroll_uses_a_quarter_of_registered_salary_per_fortnight(): void
    {
        $employee = Employee::findOrFail(3);
        $employee->update(['type' => 'partime', 'salary' => 1200, 'payroll_uses_attendance' => false]);
        $service = app(\App\Services\Dashboard\Employee\EmployeePayrollSummaryService::class);
        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 12:00', 'America/Lima'));
            $summary = $service->forStore(Store::findOrFail(1));
            $item = collect($summary['items'])->firstWhere('id', 3);
            $this->assertEquals(300, $item['amounts']['base']);
            $this->assertEquals(300, $item['amounts']['net']);
            $employee->update(['payroll_uses_attendance' => true]);
            $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 1, 'work_type' => 'home_office', 'start_time' => '09:00:00', 'end_time' => '13:00:00']);
            $summary = $service->forStore(Store::findOrFail(1));
            $item = collect($summary['items'])->firstWhere('id', 3);
            $this->assertEquals(300, $item['amounts']['base']);
            $this->assertEquals(300, $item['amounts']['net']);
        } finally { CarbonImmutable::setTestNow(); }
    }

    public function test_full_time_deducts_rest_unless_skipped_manually_and_actual_extra_time_still_counts(): void
    {
        $employee = Employee::findOrFail(3);
        $employee->update(['type' => 'fulltime']);
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 4, 'work_type' => 'onsite', 'start_time' => '10:00:00', 'end_time' => '19:00:00', 'allow_extra_hours' => true]);
        $response = $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => 3, 'date' => '2026-11-05', 'check_in' => '10:00', 'check_out' => '19:00',
        ])->assertOk()->assertJsonPath('data.minutes', 540)->assertJsonPath('data.paid_minutes', 480)
            ->assertJsonPath('data.break_minutes', 60)->assertJsonPath('data.break_skipped', false);
        $id = $response->json('data.id');
        $this->assertEquals(0, $response->json('data.salary_extra'));
        $withoutBreak = $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['break_skipped' => true])
            ->assertOk()->assertJsonPath('data.paid_minutes', 540)->assertJsonPath('data.break_minutes', 0)->assertJsonPath('data.break_skipped', true);
        $this->assertEquals(6.25, $withoutBreak->json('data.salary_extra'));
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['comment' => 'El empleado avisó que no tomó descanso'])
            ->assertOk()->assertJsonPath('data.break_skipped', true)->assertJsonPath('data.paid_minutes', 540);
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['break_skipped' => false])
            ->assertOk()->assertJsonPath('data.paid_minutes', 480);
        $lateExit = $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['check_in' => '10:00', 'check_out' => '20:00'])
            ->assertOk()->assertJsonPath('data.paid_minutes', 540)->assertJsonPath('data.break_minutes', 60);
        $this->assertEquals(6.25, $lateExit->json('data.salary_extra'));
    }

    public function test_remote_scheduled_and_manual_days_discount_rest_and_only_explicit_skipping_adds_the_hour(): void
    {
        $employee = Employee::findOrFail(3);
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 2, 'work_type' => 'home_office', 'start_time' => '10:00:00', 'end_time' => '19:00:00']);
        $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', ['start_date' => '2026-11-03', 'end_date' => '2026-11-03'])
            ->assertOk()->assertJsonPath('data.0.paid_minutes', 480)->assertJsonPath('data.0.break_minutes', 60);
        $response = $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => 3, 'date' => '2026-11-03', 'work_type' => 'home_office', 'break_skipped' => true,
        ])->assertOk()->assertJsonPath('data.paid_minutes', 540)->assertJsonPath('data.break_minutes', 0)
            ->assertJsonPath('data.break_skipped', true)->assertJsonPath('data.check_in', null)->assertJsonPath('data.check_out', null);
        $this->assertEquals(6.25, $response->json('data.salary_extra'));
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$response->json('data.id'), ['break_skipped' => false])
            ->assertOk()->assertJsonPath('data.paid_minutes', 480)->assertJsonPath('data.break_minutes', 60);
    }

    public function test_actual_worked_time_is_not_capped_by_legacy_overtime_settings(): void
    {
        $employee = Employee::findOrFail(3);
        $employee->update(['salary' => 1650, 'tolerance_minutes' => 15]);
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 5, 'work_type' => 'onsite',
            'start_time' => '10:00:00', 'end_time' => '19:00:00', 'allow_extra_hours' => false]);
        $response = $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => 3, 'date' => '2026-10-30', 'check_in' => '13:26', 'check_out' => '19:59',
        ])->assertOk()->assertJsonPath('data.minutes', 393)->assertJsonPath('data.minutes_computed', 393)
            ->assertJsonPath('data.paid_minutes', 333)->assertJsonPath('data.break_minutes', 60)->assertJsonPath('data.is_late', true);
        $this->assertEquals(-16.84, $response->json('data.salary_extra'));
        $id = $response->json('data.id');
        $worked = $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['check_in' => '10:15', 'check_out' => '19:23'])
            ->assertOk()->assertJsonPath('data.minutes', 548)->assertJsonPath('data.minutes_computed', 548)
            ->assertJsonPath('data.paid_minutes', 488)->assertJsonPath('data.break_minutes', 60);
        $this->assertEquals(0.92, $worked->json('data.salary_extra'));
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['check_in' => '10:00', 'check_out' => '19:59'])
            ->assertOk()->assertJsonPath('data.minutes', 599)->assertJsonPath('data.paid_minutes', 539);
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['break_skipped' => true])
            ->assertOk()->assertJsonPath('data.paid_minutes', 599)->assertJsonPath('data.break_minutes', 0);
        $employee->schedules()->first()->update(['allow_extra_hours' => true]);
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['break_skipped' => false])
            ->assertOk()->assertJsonPath('data.paid_minutes', 539)->assertJsonPath('data.break_minutes', 60);
    }

    public function test_attendance_without_weekly_schedule_is_visible_and_uses_employee_name(): void
    {
        Employee::find(3)->update(['date_entry' => '2026-11-03']);
        $this->getJson('/api/v1/sorelle/dashboard/employees/3')->assertOk()
            ->assertJsonPath('data.attendances.0.employee_name', 'Original name');
        $this->getJson('/api/v1/sorelle/dashboard/attendances')->assertOk()
            ->assertJsonPath('data.0.employee_name', 'Original name')->assertJsonPath('meta.total', 1);
        $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => 3, 'date' => '2026-11-03', 'check_in' => '09:00', 'check_out' => '18:00',
        ])->assertOk()->assertJsonPath('data.minutes', 540);
        $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => 3, 'date' => '2026-11-03', 'check_in' => '09:00',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => 3, 'date' => '2026-11-04', 'check_in' => '20:00', 'check_out' => '18:00',
        ])->assertUnprocessable();
    }

    public function test_cross_store_employee_attendance_schedules_and_search_are_rejected(): void
    {
        $outsider = $this->outsideEmployee();
        $this->getJson('/api/v1/sorelle/dashboard/employees/'.$outsider->id)->assertNotFound();
        $this->postJson('/api/v1/sorelle/dashboard/attendances', [
            'employee_id' => $outsider->id, 'date' => '2026-11-03', 'check_in' => '09:00',
        ])->assertUnprocessable();
        $this->getJson('/api/v1/other/dashboard/employees')->assertForbidden();
        $this->getJson('/api/v1/sorelle/dashboard/employees/'.$outsider->id.'/schedules')->assertNotFound();
        $this->postJson('/api/v1/sorelle/dashboard/employees/search', ['search' => 'Outside'])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_csv_uses_employee_document_or_clock_code_and_refuses_unknown_codes_atomically(): void
    {
        $csv = "Header\nHeader2\n0;1;Person;03/11/2026 09:00\n0;1;Person;03/11/2026 18:00\n0;12345678;Person;04/11/2026 09:15\n";
        $request = Request::create('/test', 'POST');
        $request->files->set('file', UploadedFile::fake()->createWithContent('clock.csv', $csv));
        $service = app(AttendanceService::class);
        $result = $service->upload(Store::find(1), $request);
        $this->assertSame(2, $result['processed_days']);
        $this->assertDatabaseHas('attendances', ['employee_id' => 3, 'date' => '2026-11-04', 'check_out' => null]);
        $service->upload(Store::find(1), $request);
        $this->assertDatabaseCount('attendances', 3);
        $this->assertDatabaseHas('attendances', ['employee_id' => 3, 'date' => '2026-11-03', 'break_skipped' => false]);
        DB::table('attendances')->where('employee_id', 3)->where('date', '2026-11-03')->update(['break_skipped' => true]);
        $service->upload(Store::find(1), $request);
        $this->assertDatabaseHas('attendances', ['employee_id' => 3, 'date' => '2026-11-03', 'break_skipped' => true]);
        $request = Request::create('/test', 'POST');
        $request->files->set('file', UploadedFile::fake()->createWithContent('unknown.csv', $csv."0;UNKNOWN;Person;05/11/2026 09:00\n"));
        try {
            $service->upload(Store::find(1), $request);
            $this->fail('Unknown clock codes must stop the entire upload.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $this->assertDatabaseCount('attendances', 3);
    }

    public function test_weekly_schedules_work_without_login_and_preserve_attendance_after_removal(): void
    {
        $values = ['work_type' => 'home_office', 'day_of_week' => 2, 'start_time' => '09:00', 'end_time' => '18:00', 'allow_extra_hours' => false];
        $response = $this->postJson('/api/v1/sorelle/dashboard/employees/3/schedules', $values)->assertOk();
        $id = $response->json('data.id');
        $this->postJson('/api/v1/sorelle/dashboard/employees/3/schedules', $values)->assertUnprocessable();
        $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', [
            'start_date' => '2026-11-02', 'end_date' => '2026-11-03',
        ])->assertOk()->assertJsonPath('data.0.work_type', 'home_office');
        $this->deleteJson('/api/v1/sorelle/dashboard/employees/3/schedules/'.$id)->assertOk();
        $this->assertDatabaseCount('attendances', 1);
    }

    public function test_last_workday_of_month_is_included_after_the_last_punch_for_onsite_and_remote_days(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 18:00', 'America/Lima'));
        try {
            $employee = Employee::findOrFail(3);
            $employee->update(['type' => 'partime', 'salary' => 1200]);
            $schedule = $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 1, 'work_type' => 'onsite', 'start_time' => '09:00:00', 'end_time' => '13:00:00']);
            foreach ([
                '/api/v1/sorelle/dashboard/employees/3/attendances',
                '/api/v1/sorelle/dashboard/employees/3',
            ] as $url) {
                $response = $this->getJson($url)->assertOk();
                $rows = $response->json($url === '/api/v1/sorelle/dashboard/employees/3' ? 'data.attendances' : 'data');
                $last = collect($rows)->firstWhere('date', '2026-11-30');
                $this->assertNotNull($last); $this->assertTrue($last['missing']);
                $this->assertEquals(-20, $last['salary_extra']);
            }
            $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', ['start_date' => '2026-11-16', 'end_date' => '2026-11-30'])
                ->assertOk()->assertJsonPath('data.0.date', '2026-11-30')->assertJsonPath('data.0.missing', true);
            $summary = $this->getJson('/api/v1/sorelle/dashboard/employees/3/labor-summary')->assertOk()->json('data.periods.0.attendances');
            $this->assertTrue(collect($summary)->firstWhere('date', '2026-11-30')['missing']);
            $schedule->update(['work_type' => 'home_office']);
            $this->getJson('/api/v1/sorelle/dashboard/employees/3/attendances')->assertOk()
                ->assertJsonPath('data.0.date', '2026-11-30')->assertJsonPath('data.0.work_type', 'home_office')
                ->assertJsonPath('data.0.missing', false)->assertJsonPath('data.0.paid_minutes', 240)->assertJsonPath('data.0.salary_extra', 0);
            // The same day must appear even if this employee has never recorded a punch.
            $employee->attendances()->delete();
            $this->getJson('/api/v1/sorelle/dashboard/employees/3/attendances')->assertOk()
                ->assertJsonPath('data.0.date', '2026-11-30')->assertJsonPath('data.0.paid_minutes', 240);
        } finally { CarbonImmutable::setTestNow(); }
    }

    public function test_attendance_ranges_do_not_invent_future_absences(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 18:00', 'America/Lima'));
        try {
            Employee::findOrFail(3)->schedules()->create(['store_id' => 1, 'day_of_week' => 1, 'work_type' => 'onsite', 'start_time' => '09:00:00', 'end_time' => '18:00:00']);
            $rows = $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', ['start_date' => '2026-11-16', 'end_date' => '2026-11-30'])->assertOk()->json('data');
            $this->assertNotNull(collect($rows)->firstWhere('date', '2026-11-23'));
            $this->assertNull(collect($rows)->firstWhere('date', '2026-11-30'));
        } finally { CarbonImmutable::setTestNow(); }
    }

    public function test_employee_balance_uses_its_own_payments_instead_of_payments_recorded_by_its_user(): void
    {
        DB::table('payments')->insert([
            ['store_id' => 1, 'user_id' => 999, 'amount' => 70, 'direction' => 'out', 'date' => '2026-11-01', 'paymentable_type' => Employee::class, 'paymentable_id' => 3],
            ['store_id' => 1, 'user_id' => 1, 'amount' => 999, 'direction' => 'out', 'date' => '2026-11-01', 'paymentable_type' => Employee::class, 'paymentable_id' => 999],
        ]);
        $this->getJson('/api/v1/sorelle/dashboard/employees/3')->assertOk()->assertJsonPath('data.balance', -70);
        $this->getJson('/api/v1/sorelle/dashboard/employees/3/payments')->assertOk()->assertJsonCount(1, 'data.employee_payments');
    }

    public function test_labor_summary_shows_current_and_previous_two_fortnights_without_future_absences(): void
    {
        Employee::find(3)->update(['tag_sales' => 'JENNIFER']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-06 12:00', 'America/Lima'));
        try {
            Employee::find(3)->schedules()->create([
                'store_id' => 1, 'day_of_week' => 5, 'work_type' => 'onsite',
                'start_time' => '09:00:00', 'end_time' => '19:00:00', 'allow_extra_hours' => false,
            ]);
            DB::table('attendances')->insert([
                'store_id' => 1, 'employee_id' => 3, 'date' => '2026-11-08',
                'check_in' => '09:00:00', 'check_out' => '19:00:00',
            ]);
            $response = $this->getJson('/api/v1/sorelle/dashboard/employees/3/labor-summary')->assertOk()
                ->assertJsonPath('data.employee.tag_sales', 'JENNIFER')
                ->assertJsonCount(3, 'data.periods')
                ->assertJsonPath('data.periods.0.start_date', '2026-11-01')
                ->assertJsonPath('data.periods.0.end_date', '2026-11-15')
                ->assertJsonPath('data.periods.0.computed_through', '2026-11-06')
                ->assertJsonPath('data.periods.0.recorded_days', 1)
                ->assertJsonPath('data.periods.0.missing_days', 1)
                ->assertJsonPath('data.periods.1.start_date', '2026-10-16')
                ->assertJsonPath('data.periods.1.end_date', '2026-10-31')
                ->assertJsonPath('data.periods.2.start_date', '2026-10-01');
            foreach ($response->json('data.periods.0.attendances') as $row) {
                $this->assertLessThanOrEqual('2026-11-06', $row['date']);
            }
            $outsider = $this->outsideEmployee();
            $this->getJson('/api/v1/sorelle/dashboard/employees/'.$outsider->id.'/labor-summary')->assertNotFound();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_fortnight_boundaries_cover_february_leap_years_and_year_changes(): void
    {
        try {
            foreach ([
                ['2026-03-01', '2026-02-28', '2026-02-01'],
                ['2028-03-01', '2028-02-29', '2028-02-01'],
                ['2026-01-15', '2025-12-31', '2025-12-01'],
                ['2026-01-16', '2026-01-15', '2025-12-16'],
            ] as [$today, $previousEnd, $oldestStart]) {
                CarbonImmutable::setTestNow(CarbonImmutable::parse($today.' 12:00', 'America/Lima'));
                $summary = app(EmployeeLaborSummaryService::class)->forEmployee(Store::find(1), 3);
                $this->assertSame($previousEnd, $summary['periods'][1]['end_date']);
                $this->assertSame($oldestStart, $summary['periods'][2]['start_date']);
                $this->assertCount(3, $summary['periods']);
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function outsideEmployee(): Employee
    {
        $user = User::unguarded(fn () => User::create(['name' => 'Outside', 'email' => 'outside@example.test', 'password' => 'Outside-password1']));

        return Employee::create(['store_id' => 2, 'user_id' => $user->id]);
    }

    public function test_account_credentials_are_required_and_existing_emails_cannot_be_taken_over(): void
    {
        $this->postJson('/api/v1/sorelle/dashboard/employees', ['name' => 'No login'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'password', 'roles']);
        $this->postJson('/api/v1/sorelle/dashboard/employees', [
            'name' => 'Duplicate login', 'email' => 'old@example.test', 'roles' => ['sales'],
            'password' => 'Employee-password1', 'password_confirmation' => 'Employee-password1',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_account_and_employee_creation_roll_back_together(): void
    {
        Employee::creating(function ($employee) {
            if ($employee->name === 'Rollback') {
                throw new \RuntimeException('Simulated employee failure');
            }
        });
        try {
            app(\App\Services\Dashboard\Employee\EmployeeAccountService::class)->save(Store::find(1), [
                'name' => 'Rollback', 'email' => 'rollback@example.test',
                'password' => 'Employee-password1', 'roles' => ['sales'],
            ]);
            $this->fail('A failed employee insert must roll back its account.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated employee failure', $exception->getMessage());
        } finally {
            Employee::flushEventListeners();
        }
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseCount('store_user', 1);
        $this->assertDatabaseCount('model_has_roles', 1);
    }

    public function test_password_changes_are_explicit_and_archiving_blocks_existing_erp_access(): void
    {
        $this->putJson('/api/v1/sorelle/dashboard/employees/3', [
            'name' => 'Original name', 'password' => 'Changed-password1', 'password_confirmation' => 'Mismatch-password1',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check('Original-password1', User::find(1)->password));
        $this->putJson('/api/v1/sorelle/dashboard/employees/3', [
            'name' => 'Original name', 'password' => 'Changed-password1', 'password_confirmation' => 'Changed-password1',
        ])->assertOk();
        $this->assertTrue(Hash::check('Changed-password1', User::find(1)->password));
        $this->deleteJson('/api/v1/sorelle/dashboard/employees/3')->assertOk();
        $this->assertDatabaseHas('users', ['id' => 1, 'status' => 0]);
        $this->assertFalse(Employee::find(3)->status);
        $this->assertDatabaseCount('attendances', 1);
        $this->actingAs(User::find(1), 'api');
        $this->getJson('/api/v1/sorelle/dashboard/employees')->assertForbidden();
        $this->getJson('/api/v1/sorelle/dashboard/shopify/orders')->assertForbidden();
    }

    public function test_identity_changes_in_users_are_reflected_in_employee_search_attendance_and_summary(): void
    {
        DB::table('users')->where('id', 1)->update([
            'name' => 'Canonical account name', 'email' => 'canonical@example.test',
            'phone' => '888888888', 'document_number' => '87654321',
        ]);
        $this->getJson('/api/v1/sorelle/dashboard/employees')->assertOk()
            ->assertJsonPath('data.0.name', 'Canonical account name')
            ->assertJsonPath('data.0.email', 'canonical@example.test')
            ->assertJsonPath('data.0.phone', '888888888')
            ->assertJsonPath('data.0.document_number', '87654321')
            ->assertJsonMissingPath('data.0.user');
        $this->postJson('/api/v1/sorelle/dashboard/employees/search', ['search' => 'canonical@example.test'])
            ->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/sorelle/dashboard/employees/search', ['search' => 'Original name'])
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/sorelle/dashboard/attendances')->assertOk()
            ->assertJsonPath('data.0.employee_name', 'Canonical account name');
        $this->getJson('/api/v1/sorelle/dashboard/employees/3/labor-summary')->assertOk()
            ->assertJsonPath('data.employee.name', 'Canonical account name');
        $attributes = Employee::find(3)->getAttributes();
        $this->assertArrayNotHasKey('name', $attributes);
        $this->assertArrayNotHasKey('email', $attributes);
        foreach (['phone', 'identity_id', 'document_number', 'roles'] as $field) {
            $this->assertArrayNotHasKey($field, $attributes);
        }
    }

    public function test_disabling_employee_excludes_pay_and_virtual_absences_without_deleting_history_or_blocking_login(): void
    {
        $employee = Employee::findOrFail(3);
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 1, 'work_type' => 'onsite', 'start_time' => '09:00:00', 'end_time' => '18:00:00']);
        $this->patchJson('/api/v1/sorelle/dashboard/employees/3/status', ['status' => false])
            ->assertOk()->assertJsonPath('data.status', false);
        $this->assertDatabaseHas('users', ['id' => 1, 'status' => 1]);
        $this->assertDatabaseHas('attendances', ['employee_id' => 3, 'date' => '2026-11-02']);
        $this->getJson('/api/v1/sorelle/dashboard/attendances')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', ['start_date' => '2026-11-01', 'end_date' => '2026-11-10'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.calculation_excluded', true)
            ->assertJsonPath('data.0.salary_extra', null)->assertJsonPath('data.0.salary_neto', null)
            ->assertJsonPath('data.0.paid_minutes', 540);
        $this->patchJson('/api/v1/sorelle/dashboard/employees/3/status', ['status' => true])
            ->assertOk()->assertJsonPath('data.status', true);
        $this->getJson('/api/v1/sorelle/dashboard/attendances')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.calculation_excluded', false);
        $this->patchJson('/api/v1/sorelle/dashboard/employees/3/status', ['status' => 'invalid'])->assertUnprocessable();
        $this->patchJson('/api/v1/other/dashboard/employees/3/status', ['status' => false])->assertForbidden();
        $user = User::findOrFail(1);
        $user->syncRoles(['sales']);
        $this->actingAs($user->fresh(), 'api')->patchJson('/api/v1/sorelle/dashboard/employees/3/status', ['status' => false])->assertForbidden();
        $this->assertTrue(Employee::findOrFail(3)->status);
    }

    public function test_active_employee_can_receive_full_pay_without_attendance_and_disabled_status_still_takes_priority(): void
    {
        $this->assertTrue(Employee::findOrFail(3)->payroll_uses_attendance);
        $employee = Employee::findOrFail(3);
        $employee->schedules()->create(['store_id' => 1, 'day_of_week' => 1, 'work_type' => 'onsite', 'start_time' => '09:00:00', 'end_time' => '18:00:00']);
        $this->putJson('/api/v1/sorelle/dashboard/employees/3', ['name' => 'Original name', 'payroll_uses_attendance' => false])
            ->assertOk()->assertJsonPath('data.payroll_uses_attendance', false)->assertJsonPath('data.status', true);
        $this->assertDatabaseHas('users', ['id' => 1, 'status' => 1]);
        $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', ['start_date' => '2026-11-03', 'end_date' => '2026-11-10'])
            ->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', ['start_date' => '2026-11-02', 'end_date' => '2026-11-10'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.payroll_uses_attendance', false);
        $row = app(AttendanceService::class)->describe($employee->fresh(), $employee->attendances()->first());
        $this->assertEquals(50, $row['salary_neto']);
        $this->assertEquals(0, $row['salary_extra']);
        $this->getJson('/api/v1/sorelle/dashboard/employees/3/labor-summary')->assertOk()
            ->assertJsonPath('data.employee.payroll_uses_attendance', false);
        $this->patchJson('/api/v1/sorelle/dashboard/employees/3/status', ['status' => false])->assertOk();
        $row = app(AttendanceService::class)->describe($employee->fresh(), $employee->attendances()->first());
        $this->assertNull($row['salary_neto']);
        $this->assertNull($row['salary_extra']);
        $this->patchJson('/api/v1/sorelle/dashboard/employees/3/status', ['status' => true])->assertOk();
        $this->putJson('/api/v1/sorelle/dashboard/employees/3', ['name' => 'Original name', 'payroll_uses_attendance' => true])
            ->assertOk()->assertJsonPath('data.payroll_uses_attendance', true);
        $this->postJson('/api/v1/sorelle/dashboard/employees/3/attendances/search', ['start_date' => '2026-11-03', 'end_date' => '2026-11-10'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.missing', true);
    }

    public function test_ceo_payroll_totals_only_active_store_employees_on_paydays_and_advances_sundays(): void
    {
        $service = app(\App\Services\Dashboard\Employee\EmployeePayrollSummaryService::class);
        $store = Store::findOrFail(1);
        Employee::findOrFail(3)->update(['salary' => 1650]);
        Employee::findOrFail(3)->schedules()->create(['store_id' => 1, 'day_of_week' => 1, 'work_type' => 'onsite', 'start_time' => '09:00:00', 'end_time' => '18:00:00']);
        $makeEmployee = function ($name, $salary, $status, $storeId = 1) {
            $user = User::create(['name' => $name, 'email' => $name.'@example.test', 'password' => 'Employee-password1']);
            return Employee::create(['store_id' => $storeId, 'user_id' => $user->id, 'status' => $status, 'salary' => $salary, 'payroll_uses_attendance' => false]);
        };
        $makeEmployee('Fixed', 1400, true);
        $makeEmployee('Inactive', 9000, false);
        $makeEmployee('OtherStore', 9000, true, 2);
        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-14 12:00', 'America/Lima'));
            $summary = $service->forStore($store);
            $this->assertEquals(1476.88, $summary['total_net']);
            $this->assertSame(2, $summary['employee_count']);
            $this->assertSame('2026-11-15', $summary['end_date']);
            $this->assertSame('2026-11-14', $summary['pay_date']);
            $pending = $makeEmployee('Pending', null, true);
            $summary = $service->forStore($store);
            $this->assertNull($summary['total_net']);
            $this->assertSame(1, $summary['pending_count']);
            $this->assertEquals(1476.88, $summary['totals']['net']);
            $pending->update(['salary' => 1000]);
            $this->assertEquals(1976.88, $service->forStore($store)['total_net']);
            foreach (['2026-11-13', '2026-11-15', '2026-11-16'] as $date) {
                CarbonImmutable::setTestNow(CarbonImmutable::parse($date.' 12:00', 'America/Lima'));
                $this->assertNull($service->forStore($store));
            }
            foreach (['2026-11-30', '2026-05-30', '2024-02-29'] as $date) {
                CarbonImmutable::setTestNow(CarbonImmutable::parse($date.' 12:00', 'America/Lima'));
                $this->assertSame($date, $service->forStore($store)['pay_date']);
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_justified_absence_counts_the_scheduled_day_without_deduction_and_support_is_optional_and_private(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        Employee::findOrFail(3)->schedules()->create(['store_id' => 1, 'day_of_week' => 1, 'work_type' => 'onsite', 'start_time' => '09:00:00', 'end_time' => '18:00:00']);
        $input = ['employee_id' => 3, 'date' => '2026-11-09', 'reason' => 'Descanso médico autorizado'];
        $this->postJson('/api/v1/sorelle/dashboard/attendances/justify', [...$input, 'reason' => ''])->assertUnprocessable();
        $response = $this->postJson('/api/v1/sorelle/dashboard/attendances/justify', $input)
            ->assertOk()->assertJsonPath('data.absence_justified', true)->assertJsonPath('data.missing', false)
            ->assertJsonPath('data.incomplete', false)->assertJsonPath('data.paid_minutes', 480)
            ->assertJsonPath('data.justified_by', 1)->assertJsonCount(0, 'data.justification_documents');
        $this->assertEquals(0, $response->json('data.salary_extra'));
        $id = $response->json('data.id');
        $this->postJson('/api/v1/sorelle/dashboard/attendances/justify', [...$input, 'reason' => 'Motivo corregido'])
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->putJson('/api/v1/sorelle/dashboard/attendances/'.$id, ['check_in' => '09:00', 'check_out' => '18:00'])->assertUnprocessable();
        $upload = $this->post('/api/v1/sorelle/dashboard/attendances/'.$id.'/justification-documents', ['file' => UploadedFile::fake()->create('sustento.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.name', 'sustento.pdf');
        $documentId = $upload->json('data.id');
        $this->get('/api/v1/sorelle/dashboard/attendances/'.$id.'/justification-documents/'.$documentId)->assertOk()->assertDownload('sustento.pdf');
        $this->getJson('/api/v1/sorelle/dashboard/attendances/'.$id)->assertOk()->assertJsonCount(1, 'data.justification_documents');
        $this->post('/api/v1/sorelle/dashboard/attendances/'.$id.'/justification-documents', ['file' => UploadedFile::fake()->create('script.html', 1, 'text/html')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->get('/api/v1/other/dashboard/attendances/'.$id.'/justification-documents/'.$documentId)->assertForbidden();
        $this->postJson('/api/v1/sorelle/dashboard/attendances/justify', [...$input, 'date' => '2026-11-02'])->assertUnprocessable();
        $user = User::findOrFail(1);
        $user->syncRoles(['sales']);
        $this->actingAs($user->fresh(), 'api')->postJson('/api/v1/sorelle/dashboard/attendances/justify', $input)->assertForbidden();
    }

    public function test_justification_images_store_three_private_sizes_and_repair_legacy_originals(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $attendance = \App\Models\Attendance::create(['store_id' => 1, 'employee_id' => 3, 'date' => '2026-11-09', 'absence_justified' => true]);
        $image = UploadedFile::fake()->image('sustento.png', 1600, 900);
        $response = $this->post('/api/v1/sorelle/dashboard/attendances/'.$attendance->id.'/justification-documents', ['file' => $image], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.is_image', true)->assertJsonPath('data.name', 'sustento.png');
        $document = \App\Models\Image::findOrFail($response->json('data.id'));
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        foreach (['thumbnail' => 360, 'medium' => 750, 'large' => 1600] as $variant => $width) {
            $this->assertTrue($disk->exists($document->{$variant}));
            $this->assertSame($width, \Intervention\Image\Laravel\Facades\Image::read($disk->get($document->{$variant}))->width());
            $this->get('/api/v1/sorelle/dashboard/attendances/'.$attendance->id.'/justification-documents/'.$document->id.'?variant='.$variant)->assertOk();
        }
        $this->assertSame($image->get(), $disk->get($document->large));
        $this->getJson('/api/v1/sorelle/dashboard/attendances/'.$attendance->id)->assertOk()->assertJsonPath('data.justification_documents.0.is_image', true);
        $disk->delete([$document->thumbnail, $document->medium]);
        $document->update(['thumbnail' => null, 'medium' => null]);
        $this->get('/api/v1/sorelle/dashboard/attendances/'.$attendance->id.'/justification-documents/'.$document->id.'?variant=thumbnail')->assertOk();
        $document->refresh();
        $this->assertTrue($disk->exists($document->thumbnail));
        $this->assertTrue($disk->exists($document->medium));
        $this->getJson('/api/v1/sorelle/dashboard/attendances/'.$attendance->id.'/justification-documents/'.$document->id.'?variant=invalid')->assertUnprocessable();
    }

    public function test_work_status_is_stored_on_employee_and_can_differ_from_account_access(): void
    {
        $this->assertTrue(Employee::find(3)->status);
        DB::table('users')->where('id', 1)->update(['status' => false]);
        $this->assertTrue(Employee::find(3)->status);
        $this->assertFalse((bool) Employee::find(3)->user->status);
        DB::table('users')->where('id', 1)->update(['status' => true]);

        $this->putJson('/api/v1/sorelle/dashboard/employees/3', [
            'name' => 'Original name', 'status' => false,
        ])->assertOk()->assertJsonPath('data.status', false);
        $this->assertDatabaseHas('employees', ['id' => 3, 'status' => 0]);
        $this->assertDatabaseHas('users', ['id' => 1, 'status' => 0]);
    }

    public function test_personal_fields_are_updated_in_users_and_remain_searchable_for_attendance(): void
    {
        $this->putJson('/api/v1/sorelle/dashboard/employees/3', [
            'name' => 'Original name', 'phone' => '777777777', 'document_number' => '87654321',
        ])->assertOk()->assertJsonPath('data.phone', '777777777');
        $this->assertDatabaseHas('users', ['id' => 1, 'phone' => '777777777', 'document_number' => '87654321']);
        $this->postJson('/api/v1/sorelle/dashboard/employees/search', ['search' => '87654321'])
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/sorelle/dashboard/attendances?search=777777777')
            ->assertOk()->assertJsonCount(1, 'data');
    }
}
