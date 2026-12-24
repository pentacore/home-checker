<?php

declare(strict_types=1);

// Laravel's own file has the other options. Only what differs is here.
return [
    // A login with a hash of another cost than `BCRYPT_ROUNDS` would save the password again, as it was read before it was
    // checked. That undoes a password chosen meanwhile, and looks like a change, which ends the person's one-time link. A
    // password gets the current cost when it is next changed.
    'rehash_on_login' => false,
];
