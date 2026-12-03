<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\LoginController;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** /login?back=: a customer goes back to the page of the site after the login (.claude/plans/PIANO_PREFERITI.md). */
class LoginBackTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $role): User
    {
        $user = User::factory()->create(['password' => Hash::make('secret123')]);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function loginFrom(string $back, User $user)
    {
        $this->get('/login?back='.urlencode($back))->assertOk();

        return $this->post('/login', ['email' => $user->email, 'password' => 'secret123']);
    }

    public function testCustomerGoesBackToThePageOfTheSite()
    {
        $this->loginFrom('/chosen-restaurant-menu-and-details/pizza-roma', $this->account(User::CUSTOMER))
            ->assertRedirect('/chosen-restaurant-menu-and-details/pizza-roma');
    }

    public function testOtherHostsAreIgnored()
    {
        foreach (['//evil.test/x', '/\\evil.test', 'https://evil.test/'] as $back) {
            $this->loginFrom($back, $this->account(User::CUSTOMER))->assertRedirect('/');
            $this->post('/logout');
        }
    }

    public function testPartnersAndAdminsLandInTheirArea()
    {
        $this->loginFrom('/saved', $this->account(User::RESTAURATEUR))->assertRedirect('/admin');
        $this->post('/logout');
        $this->loginFrom('/saved', $this->account(User::ADMIN))->assertRedirect('/platform');
    }

    public function testAPlainLoginPageForgetsAnOldBack()
    {
        $user = $this->account(User::CUSTOMER);
        $this->get('/login?back=/saved');
        $this->get('/login');

        $this->post('/login', ['email' => $user->email, 'password' => 'secret123'])->assertRedirect('/');
    }

    public function testSafeBackPaths()
    {
        $this->assertTrue(LoginController::isSafeBack('/saved'));
        $this->assertTrue(LoginController::isSafeBack('/my-orders?page=2'));
        $this->assertFalse(LoginController::isSafeBack('//evil.test'));
        $this->assertFalse(LoginController::isSafeBack('/\\evil.test'));
        $this->assertFalse(LoginController::isSafeBack('saved'));
        $this->assertFalse(LoginController::isSafeBack(['/saved']));
        $this->assertFalse(LoginController::isSafeBack('/'.str_repeat('a', 300)));
    }
}
