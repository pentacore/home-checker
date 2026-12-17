<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Tests\Support\TestDatabase;

abstract class TestCase extends BaseTestCase
{
    /**
     * The database must exist before `RefreshDatabase` (one of these traits) migrates it.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits(): array
    {
        TestDatabase::ensureExists();

        return parent::setUpTraits();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
