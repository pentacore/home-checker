<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines contain the default error messages used by
    | the validator class. Some of these rules have multiple versions such
    | as the size rules. Feel free to tweak each of these messages here.
    |
    */

    'accepted' => 'Fältet :attribute måste accepteras.',
    'accepted_if' => 'Fältet :attribute måste accepteras när :other är :value.',
    'active_url' => 'Fältet :attribute måste vara en giltig webbadress.',
    'after' => 'Fältet :attribute måste vara ett datum efter :date.',
    'after_or_equal' => 'Fältet :attribute måste vara ett datum efter eller lika med :date.',
    'alpha' => 'Fältet :attribute får endast innehålla bokstäver.',
    'alpha_dash' => 'Fältet :attribute får endast innehålla bokstäver, siffror, bindestreck och understreck.',
    'alpha_num' => 'Fältet :attribute får endast innehålla bokstäver och siffror.',
    'any_of' => 'Fältet :attribute är ogiltigt.',
    'array' => 'Fältet :attribute måste vara en lista.',
    'array_keys' => 'Fältet :attribute får endast innehålla följande nycklar: :values.',
    'ascii' => 'Fältet :attribute får endast innehålla alfanumeriska tecken och symboler på en byte.',
    'base64' => 'Fältet :attribute måste vara en giltig Base64-sträng.',
    'before' => 'Fältet :attribute måste vara ett datum före :date.',
    'before_or_equal' => 'Fältet :attribute måste vara ett datum före eller lika med :date.',
    'between' => [
        'array' => 'Fältet :attribute måste innehålla mellan :min och :max objekt.',
        'file' => 'Fältet :attribute måste vara mellan :min och :max kilobyte.',
        'numeric' => 'Fältet :attribute måste vara mellan :min och :max.',
        'string' => 'Fältet :attribute måste vara mellan :min och :max tecken.',
    ],
    'boolean' => 'Fältet :attribute måste vara sant eller falskt.',
    'can' => 'Fältet :attribute innehåller ett otillåtet värde.',
    'confirmed' => 'Bekräftelsen av fältet :attribute stämmer inte överens.',
    'contains' => 'Fältet :attribute saknar ett obligatoriskt värde.',
    'current_password' => 'Lösenordet är felaktigt.',
    'date' => 'Fältet :attribute måste vara ett giltigt datum.',
    'date_equals' => 'Fältet :attribute måste vara ett datum lika med :date.',
    'date_format' => 'Fältet :attribute måste ha formatet :format.',
    'decimal' => 'Fältet :attribute måste ha :decimal decimaler.',
    'declined' => 'Fältet :attribute måste avvisas.',
    'declined_if' => 'Fältet :attribute måste avvisas när :other är :value.',
    'different' => 'Fältet :attribute och :other måste vara olika.',
    'digits' => 'Fältet :attribute måste bestå av :digits siffror.',
    'digits_between' => 'Fältet :attribute måste bestå av mellan :min och :max siffror.',
    'dimensions' => 'Fältet :attribute har ogiltiga bilddimensioner.',
    'distinct' => 'Fältet :attribute innehåller ett dubblettvärde.',
    'doesnt_contain' => 'Fältet :attribute får inte innehålla något av följande: :values.',
    'doesnt_end_with' => 'Fältet :attribute får inte sluta med något av följande: :values.',
    'doesnt_start_with' => 'Fältet :attribute får inte börja med något av följande: :values.',
    'email' => 'Fältet :attribute måste vara en giltig e-postadress.',
    'encoding' => 'Fältet :attribute måste vara kodat i :encoding.',
    'ends_with' => 'Fältet :attribute måste sluta med något av följande: :values.',
    'enum' => 'Det valda värdet för :attribute är ogiltigt.',
    'exists' => 'Det valda värdet för :attribute är ogiltigt.',
    'extensions' => 'Fältet :attribute måste ha en av följande filändelser: :values.',
    'file' => 'Fältet :attribute måste vara en fil.',
    'filled' => 'Fältet :attribute måste ha ett värde.',
    'gt' => [
        'array' => 'Fältet :attribute måste innehålla fler än :value objekt.',
        'file' => 'Fältet :attribute måste vara större än :value kilobyte.',
        'numeric' => 'Fältet :attribute måste vara större än :value.',
        'string' => 'Fältet :attribute måste vara längre än :value tecken.',
    ],
    'gte' => [
        'array' => 'Fältet :attribute måste innehålla :value objekt eller fler.',
        'file' => 'Fältet :attribute måste vara större än eller lika med :value kilobyte.',
        'numeric' => 'Fältet :attribute måste vara större än eller lika med :value.',
        'string' => 'Fältet :attribute måste vara minst :value tecken långt.',
    ],
    'hex_color' => 'Fältet :attribute måste vara en giltig hexadecimal färg.',
    'image' => 'Fältet :attribute måste vara en bild.',
    'in' => 'Det valda värdet för :attribute är ogiltigt.',
    'in_array' => 'Fältet :attribute måste finnas i :other.',
    'in_array_keys' => 'Fältet :attribute måste innehålla minst en av följande nycklar: :values.',
    'integer' => 'Fältet :attribute måste vara ett heltal.',
    'ip' => 'Fältet :attribute måste vara en giltig IP-adress.',
    'ipv4' => 'Fältet :attribute måste vara en giltig IPv4-adress.',
    'ipv6' => 'Fältet :attribute måste vara en giltig IPv6-adress.',
    'json' => 'Fältet :attribute måste vara en giltig JSON-sträng.',
    'list' => 'Fältet :attribute måste vara en lista.',
    'lowercase' => 'Fältet :attribute måste vara skrivet med små bokstäver.',
    'lt' => [
        'array' => 'Fältet :attribute måste innehålla färre än :value objekt.',
        'file' => 'Fältet :attribute måste vara mindre än :value kilobyte.',
        'numeric' => 'Fältet :attribute måste vara mindre än :value.',
        'string' => 'Fältet :attribute måste vara kortare än :value tecken.',
    ],
    'lte' => [
        'array' => 'Fältet :attribute får inte innehålla fler än :value objekt.',
        'file' => 'Fältet :attribute måste vara mindre än eller lika med :value kilobyte.',
        'numeric' => 'Fältet :attribute måste vara mindre än eller lika med :value.',
        'string' => 'Fältet :attribute får vara högst :value tecken långt.',
    ],
    'mac_address' => 'Fältet :attribute måste vara en giltig MAC-adress.',
    'max' => [
        'array' => 'Fältet :attribute får inte innehålla fler än :max objekt.',
        'file' => 'Fältet :attribute får inte vara större än :max kilobyte.',
        'numeric' => 'Fältet :attribute får inte vara större än :max.',
        'string' => 'Fältet :attribute får inte vara längre än :max tecken.',
    ],
    'max_digits' => 'Fältet :attribute får inte ha fler än :max siffror.',
    'mimes' => 'Fältet :attribute måste vara en fil av typen: :values.',
    'mimetypes' => 'Fältet :attribute måste vara en fil av typen: :values.',
    'min' => [
        'array' => 'Fältet :attribute måste innehålla minst :min objekt.',
        'file' => 'Fältet :attribute måste vara minst :min kilobyte.',
        'numeric' => 'Fältet :attribute måste vara minst :min.',
        'string' => 'Fältet :attribute måste vara minst :min tecken långt.',
    ],
    'min_digits' => 'Fältet :attribute måste ha minst :min siffror.',
    'missing' => 'Fältet :attribute måste saknas.',
    'missing_if' => 'Fältet :attribute måste saknas när :other är :value.',
    'missing_unless' => 'Fältet :attribute måste saknas om inte :other är :value.',
    'missing_with' => 'Fältet :attribute måste saknas när :values finns.',
    'missing_with_all' => 'Fältet :attribute måste saknas när :values finns.',
    'multiple_of' => 'Fältet :attribute måste vara en multipel av :value.',
    'not_in' => 'Det valda värdet för :attribute är ogiltigt.',
    'not_regex' => 'Formatet på fältet :attribute är ogiltigt.',
    'numeric' => 'Fältet :attribute måste vara ett tal.',
    'password' => [
        'letters' => 'Fältet :attribute måste innehålla minst en bokstav.',
        'mixed' => 'Fältet :attribute måste innehålla minst en stor och en liten bokstav.',
        'numbers' => 'Fältet :attribute måste innehålla minst en siffra.',
        'symbols' => 'Fältet :attribute måste innehålla minst en symbol.',
        'uncompromised' => 'Det angivna värdet för :attribute har förekommit i ett dataläckage. Välj ett annat värde för :attribute.',
    ],
    'present' => 'Fältet :attribute måste finnas med.',
    'present_if' => 'Fältet :attribute måste finnas med när :other är :value.',
    'present_unless' => 'Fältet :attribute måste finnas med om inte :other är :value.',
    'present_with' => 'Fältet :attribute måste finnas med när :values finns.',
    'present_with_all' => 'Fältet :attribute måste finnas med när :values finns.',
    'prohibited' => 'Fältet :attribute är inte tillåtet.',
    'prohibited_if' => 'Fältet :attribute är inte tillåtet när :other är :value.',
    'prohibited_if_accepted' => 'Fältet :attribute är inte tillåtet när :other är accepterat.',
    'prohibited_if_declined' => 'Fältet :attribute är inte tillåtet när :other är avvisat.',
    'prohibited_unless' => 'Fältet :attribute är inte tillåtet om inte :other finns bland :values.',
    'prohibits' => 'Fältet :attribute tillåter inte att :other finns med.',
    'regex' => 'Formatet på fältet :attribute är ogiltigt.',
    'required' => 'Fältet :attribute måste fyllas i.',
    'required_array_keys' => 'Fältet :attribute måste innehålla poster för: :values.',
    'required_if' => 'Fältet :attribute måste fyllas i när :other är :value.',
    'required_if_accepted' => 'Fältet :attribute måste fyllas i när :other är accepterat.',
    'required_if_declined' => 'Fältet :attribute måste fyllas i när :other är avvisat.',
    'required_unless' => 'Fältet :attribute måste fyllas i om inte :other finns bland :values.',
    'required_with' => 'Fältet :attribute måste fyllas i när :values finns.',
    'required_with_all' => 'Fältet :attribute måste fyllas i när :values finns.',
    'required_without' => 'Fältet :attribute måste fyllas i när :values saknas.',
    'required_without_all' => 'Fältet :attribute måste fyllas i när inget av :values finns.',
    'same' => 'Fältet :attribute måste stämma överens med :other.',
    'size' => [
        'array' => 'Fältet :attribute måste innehålla :size objekt.',
        'file' => 'Fältet :attribute måste vara :size kilobyte.',
        'numeric' => 'Fältet :attribute måste vara :size.',
        'string' => 'Fältet :attribute måste vara :size tecken långt.',
    ],
    'starts_with' => 'Fältet :attribute måste börja med något av följande: :values.',
    'string' => 'Fältet :attribute måste vara text.',
    'timezone' => 'Fältet :attribute måste vara en giltig tidszon.',
    'unique' => 'Värdet för :attribute används redan.',
    'uploaded' => 'Det gick inte att ladda upp :attribute.',
    'uppercase' => 'Fältet :attribute måste vara skrivet med stora bokstäver.',
    'url' => 'Fältet :attribute måste vara en giltig webbadress.',
    'ulid' => 'Fältet :attribute måste vara ett giltigt ULID.',
    'uuid' => 'Fältet :attribute måste vara ett giltigt UUID.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Here you may specify custom validation messages for attributes using the
    | convention "attribute.rule" to name the lines. This makes it quick to
    | specify a specific custom language line for a given attribute rule.
    |
    */

    'custom' => [
        'attribute-name' => [
            'rule-name' => 'custom-message',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | The following language lines are used to swap our attribute placeholder
    | with something more reader friendly such as "E-Mail Address" instead
    | of "email". This simply helps us make our message more expressive.
    |
    */

    'attributes' => [
        'name' => 'namn',
        'email' => 'e-postadress',
        'password' => 'lösenord',
        'password_confirmation' => 'bekräftelse av lösenord',
        'current_password' => 'nuvarande lösenord',
        'code' => 'kod',
        'recovery_code' => 'återställningskod',
        'locale' => 'språk',
    ],

];
