<?php

declare(strict_types=1);

use Tests\Support\RandomHome;

it('keeps the rule of the overview in random households 51 to 100', fn () => RandomHome::checkAll(51, 100));
