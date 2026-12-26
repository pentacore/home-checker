<?php

declare(strict_types=1);

use Tests\Support\RandomHome;

it('keeps the rule of the overview in random households 101 to 150', fn () => RandomHome::checkAll(101, 150));
