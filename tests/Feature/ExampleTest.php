<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_health_check_responds_and_no_pages_are_rendered(): void
    {
        $this->get('/up')->assertOk();
        $this->get('/')->assertNotFound();
        $this->get('/login')->assertNotFound();
        $this->get('/office')->assertNotFound();
    }
}
