<?php

declare(strict_types=1);

use Tests\Support\RandomHome;

it('keeps the rule of the overview in random households 151 to 200', fn () => RandomHome::checkAll(151, 200));
