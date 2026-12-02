<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_landing_page_is_available(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('ORVANTA')
            ->assertSee('Lebih dekat dengan')
            ->assertSee('id="fitur"', false)
            ->assertSee('id="tentang"', false);
    }
}
