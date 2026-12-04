<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthAndAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_successfully_with_default_user_role_and_hashed_password(): void
    {
        $response = $this->post('/register', [
            'name' => 'Jane Staff',
            'email' => 'jane@institute.test',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
            'role' => 'admin',
        ]);

        $response->assertRedirect(route('courses.index'));
        $this->assertAuthenticated();

        $user = User::where('email', 'jane@institute.test')->firstOrFail();
        $this->assertSame('user', $user->role);
        $this->assertNotSame('Secret123!', $user->password);
        $this->assertTrue(Hash::check('Secret123!', $user->password));
    }

    public function test_registration_validation_rejects_invalid_inputs(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->post('/register', [])
            ->assertSessionHasErrors(['name', 'email', 'password']);

        $this->post('/register', [
            'name' => 'Test',
            'email' => 'not-an-email',
            'password' => 'Secret123!',
            'password_confirmation' => 'Mismatch123!',
        ])->assertSessionHasErrors(['email', 'password']);

        $this->post('/register', [
            'name' => 'Test',
            'email' => 'taken@example.com',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
        ])->assertSessionHasErrors(['email']);

        $this->assertGuest();
    }

    public function test_user_can_login_and_session_is_regenerated(): void
    {
        $user = User::factory()->create([
            'email' => 'staff@example.com',
            'password' => 'Password123!',
        ]);

        $oldSessionId = session()->getId();

        $response = $this->post('/login', [
            'email' => 'staff@example.com',
            'password' => 'Password123!',
        ]);

        $response->assertRedirect(route('courses.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($oldSessionId, session()->getId());
    }

    public function test_invalid_login_is_rejected_without_revealing_account_existence(): void
    {
        User::factory()->create([
            'email' => 'staff@example.com',
            'password' => 'Password123!',
        ]);

        $wrongPassword = $this->post('/login', [
            'email' => 'staff@example.com',
            'password' => 'WrongPass!',
        ]);
        $wrongPassword->assertSessionHasErrors('email');
        $this->assertGuest();

        $wrongEmail = $this->post('/login', [
            'email' => 'missing@example.com',
            'password' => 'WrongPass!',
        ]);
        $wrongEmail->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_unauthenticated_users_cannot_access_protected_routes(): void
    {
        $this->get('/courses')->assertRedirect(route('login'));
        $this->get('/courses/create')->assertRedirect(route('login'));
        $this->get('/students')->assertRedirect(route('login'));
        $this->get('/students/create')->assertRedirect(route('login'));
    }

    public function test_logout_invalidates_session_and_blocks_protected_pages(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/logout')
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get('/courses')->assertRedirect(route('login'));
        $this->get('/students')->assertRedirect(route('login'));
    }

    public function test_navbar_renders_guest_and_authenticated_links(): void
    {
        $this->get('/login')
            ->assertSee('Register')
            ->assertSee('Login')
            ->assertDontSee('Log Out');

        $user = User::factory()->create();
        $this->actingAs($user)
            ->get('/courses')
            ->assertSee('Courses')
            ->assertSee('Students')
            ->assertSee('Log Out')
            ->assertDontSee('Register');
    }

    public function test_creating_course_sets_authenticated_user_id_and_ignores_spoofed_user_id(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $this->actingAs($userA)->post('/courses', [
            'name' => 'Laravel Security',
            'description' => 'Gates and auth',
            'duration' => 6,
            'fee' => 250,
            'difficulty' => 'Medium',
            'is_active' => '1',
            'user_id' => $userB->id,
        ])->assertRedirect(route('courses.index'));

        $this->assertDatabaseHas('courses', [
            'name' => 'Laravel Security',
            'user_id' => $userA->id,
        ]);
    }

    public function test_owner_isolation_prevents_other_users_from_accessing_or_modifying_courses(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $courseA = $userA->courses()->create([
            'name' => 'User A Course',
            'description' => 'Private',
            'duration' => 8,
            'fee' => 300,
            'difficulty' => 'Easy',
            'is_active' => true,
        ]);

        $this->actingAs($userB)->get('/courses')
            ->assertOk()
            ->assertDontSee('User A Course');

        $this->actingAs($userB)->get("/courses/{$courseA->id}")->assertForbidden();
        $this->actingAs($userB)->get("/courses/{$courseA->id}/edit")->assertForbidden();
        $this->actingAs($userB)->put("/courses/{$courseA->id}", [
            'name' => 'Hacked',
            'duration' => 1,
            'fee' => 10,
            'difficulty' => 'Easy',
        ])->assertForbidden();
        $this->actingAs($userB)->delete("/courses/{$courseA->id}")->assertForbidden();

        $this->assertDatabaseHas('courses', ['id' => $courseA->id, 'name' => 'User A Course']);
    }

    public function test_students_are_shared_across_all_registered_users(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $this->actingAs($userA)->post('/students', [
            'name' => 'Shared Student',
            'email' => 'shared@student.test',
            'phone' => '9800000000',
        ])->assertRedirect(route('students.index'));

        $student = Student::where('email', 'shared@student.test')->firstOrFail();

        $this->actingAs($userB)->get('/students')->assertOk()->assertSee('Shared Student');
        $this->actingAs($userB)->get("/students/{$student->id}")->assertOk();
        $this->actingAs($userB)->get("/students/{$student->id}/edit")->assertOk();
    }

    public function test_admin_seeder_and_admin_full_access_to_all_courses_and_students(): void
    {
        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue(Hash::check('Admin@123', $admin->password));

        $regularUser = User::factory()->create();
        $course = $regularUser->courses()->create([
            'name' => 'Staff Course',
            'description' => 'Owned by regular user',
            'duration' => 10,
            'fee' => 450,
            'difficulty' => 'Hard',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->get('/courses')->assertOk()->assertSee('Staff Course');
        $this->actingAs($admin)->get("/courses/{$course->id}")->assertOk();
        $this->actingAs($admin)->get("/courses/{$course->id}/edit")->assertOk();
        $this->actingAs($admin)->put("/courses/{$course->id}", [
            'name' => 'Updated By Admin',
            'description' => 'Admin edit',
            'duration' => 12,
            'fee' => 500,
            'difficulty' => 'Hard',
            'is_active' => '1',
        ])->assertRedirect(route('courses.show', $course));

        $this->assertDatabaseHas('courses', [
            'id' => $course->id,
            'name' => 'Updated By Admin',
        ]);

        $this->actingAs($admin)->delete("/courses/{$course->id}")
            ->assertRedirect(route('courses.index'));
        $this->assertDatabaseMissing('courses', ['id' => $course->id]);
    }
}
