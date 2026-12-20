<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandLogoTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_shows_the_wms_logo_and_uses_it_as_favicon(): void
    {
        $logo = asset('images/logo.svg');

        $response = $this->get('/admin/login');

        $response->assertOk();
        $response->assertSee('<link rel="icon" href="'.$logo.'"', false);
        $response->assertSee('src="'.$logo.'" alt="WMS"', false);
        $this->assertFileExists(public_path('images/logo.svg'));
    }

    public function test_panel_header_shows_the_wms_logo_after_login(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $response = $this->actingAs($admin)->get('/admin');

        $response->assertOk();
        $response->assertSee('src="'.asset('images/logo.svg').'" alt="WMS"', false);
    }
}
