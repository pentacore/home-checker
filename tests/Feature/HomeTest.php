<?php

declare(strict_types=1);

it('shows the welcome page', function (): void {
    $this->get('/')->assertOk();
});
