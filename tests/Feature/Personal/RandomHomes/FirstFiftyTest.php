<?php

declare(strict_types=1);

use Tests\Support\RandomHome;

it('keeps the rule of the overview in random households 1 to 50', fn () => RandomHome::checkAll(1, 50));
