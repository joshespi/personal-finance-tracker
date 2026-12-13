<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DonatePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_venmo_link_and_qr_when_configured(): void
    {
        config(['donate.venmo_username' => 'Josh-Espinoza-18']);

        $this->actingAs(User::factory()->create())
            ->get(route('donate'))
            ->assertOk()
            ->assertSeeText('@Josh-Espinoza-18')
            ->assertSee('href="https://venmo.com/u/Josh-Espinoza-18"', false)
            ->assertSee('data-qr="https://venmo.com/u/Josh-Espinoza-18"', false);
    }

    public function test_hides_venmo_section_when_username_blank(): void
    {
        config(['donate.venmo_username' => '']);

        $this->actingAs(User::factory()->create())
            ->get(route('donate'))
            ->assertOk()
            ->assertDontSee('venmo.com', false);
    }

    public function test_bitcoin_card_renders_qr_from_address(): void
    {
        config(['donate.btc_address' => 'bc1qexampleaddress0000']);

        $this->actingAs(User::factory()->create())
            ->get(route('donate'))
            ->assertOk()
            ->assertSee('data-qr="bc1qexampleaddress0000"', false);
    }

    public function test_venmo_handle_is_url_encoded_in_link_and_qr(): void
    {
        config(['donate.venmo_username' => 'a b/c']);

        $this->actingAs(User::factory()->create())
            ->get(route('donate'))
            ->assertOk()
            ->assertSee('href="https://venmo.com/u/a%20b%2Fc"', false)
            ->assertSee('data-qr="https://venmo.com/u/a%20b%2Fc"', false);
    }

    public function test_about_page_names_configured_tip_methods(): void
    {
        config(['donate.venmo_username' => 'someone', 'donate.btc_address' => 'bc1qexampleaddress0000']);

        $this->actingAs(User::factory()->create())
            ->get(route('about'))
            ->assertOk()
            ->assertSeeText('Venmo, Bitcoin or')
            ->assertSeeText('GitHub Sponsors');
    }

    public function test_about_page_omits_unconfigured_tip_methods(): void
    {
        config(['donate.venmo_username' => '', 'donate.btc_address' => '']);

        $this->actingAs(User::factory()->create())
            ->get(route('about'))
            ->assertOk()
            ->assertDontSeeText('Venmo')
            ->assertDontSeeText('Bitcoin')
            ->assertSeeText('GitHub Sponsors');
    }
}
