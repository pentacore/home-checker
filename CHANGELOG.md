# [2.10.0](https://github.com/pentacore/home-checker/compare/v2.9.0...v2.10.0) (2026-12-27)

### Features

* show what is left to pay on the mortgage page ([c0da6cf](https://github.com/pentacore/home-checker/commit/c0da6cfac8cb4117d605962a217801b753e3f886))

# [2.9.0](https://github.com/pentacore/home-checker/compare/v2.8.0...v2.9.0) (2026-12-27)

### Bug Fixes

* call the lowest amount of a loan one thing ([4c85cdb](https://github.com/pentacore/home-checker/commit/4c85cdbfdd724756cbf9886a64037c710461e33c))
* count an ended card once when it is moved ([d44ad93](https://github.com/pentacore/home-checker/commit/d44ad934baa0d6f1090df3148a704c6d3c2112be))
* keep a comment on a debt from storing a payment ([24e34f4](https://github.com/pentacore/home-checker/commit/24e34f45cff8228a57a3309fd4ba252e41fc8d8d))
* keep older balances with the loans they are about ([97a37f4](https://github.com/pentacore/home-checker/commit/97a37f46f509d63eb57ec7d77ce85aac60aa6393))
* keep what an ended card still owes in the history ([b528a6f](https://github.com/pentacore/home-checker/commit/b528a6f7edfb8bcfe51a837f5d679315866b592f))
* keep what was borrowed, comments and allowed months in the debt dialogs ([501f4a1](https://github.com/pentacore/home-checker/commit/501f4a1594244f489baa041f17a0ca026b21f36f))
* name every debt the history lacks ([ab3bd6b](https://github.com/pentacore/home-checker/commit/ab3bd6b068a044b7fa2b051344b3010cc0faf24e))
* refuse a payment on a debt that owes nothing ([dac2e6d](https://github.com/pentacore/home-checker/commit/dac2e6d370aecb6d5b56eb94735893fbbd0bcbfa))
* say by plan in a closed month without a line of the debt ([4bb9c1d](https://github.com/pentacore/home-checker/commit/4bb9c1dcc437ed573f18767a077af6bf482faf9d))
* say by plan only where a payment is guessed ([59fb460](https://github.com/pentacore/home-checker/commit/59fb46043254538a10ee85c135a7b130dac2edee))
* say which older balance is refused ([3985c70](https://github.com/pentacore/home-checker/commit/3985c70d44323d77e6cbb4645b112aba51ad5a66))
* tell when the total of the debts cannot be worked out ([140e7d8](https://github.com/pentacore/home-checker/commit/140e7d8048e799140bb10e802608600ff406b362))

### Features

* add the history of debts to the API and MCP ([2d9cc00](https://github.com/pentacore/home-checker/commit/2d9cc006ca964ba5d7152d993628b120ae124abf))
* add up the history of all debts ([8cbaf4f](https://github.com/pentacore/home-checker/commit/8cbaf4f734e3a540aada4854ef32786426b3f7f9))
* choose what was paid on a debt ([9df009e](https://github.com/pentacore/home-checker/commit/9df009ebbbe86a0ceb8bf8b4849faf0cd5a4e642))
* explain a debt month by month ([2891b6e](https://github.com/pentacore/home-checker/commit/2891b6e1431cb6dc0123665f8a090702750920f3))
* show the history of the debts ([2ff0426](https://github.com/pentacore/home-checker/commit/2ff0426e655cbaf761e14d34fd5fda0cd1950d9a))
* store what the history of debts needs ([f41de5c](https://github.com/pentacore/home-checker/commit/f41de5c3482ac81215d240e3f675919c69ede81a))
* work out the lowest amount of a loan ([6977c4e](https://github.com/pentacore/home-checker/commit/6977c4eab056103291cf3d69a7eb129fe0a6032f))

# [2.8.0](https://github.com/pentacore/home-checker/compare/v2.7.0...v2.8.0) (2026-12-26)

### Bug Fixes

* check the lowest amounts also when a loan is removed ([e7f69d4](https://github.com/pentacore/home-checker/commit/e7f69d456ec78853c1eb4dd644cd2a4e990fcbb2))
* count a debt that moves next month in what is left ([6960902](https://github.com/pentacore/home-checker/commit/6960902d053d15b8362c01c807b577f66ce97c6a))
* **deps:** update carbon for its security advisories ([cd33a6b](https://github.com/pentacore/home-checker/commit/cd33a6b14521c5bd22f5e68dbfe27ffd19c7840f))
* keep a picked move and suggest months a loan can take ([5c035b1](https://github.com/pentacore/home-checker/commit/5c035b1d286bdab1021c875c60147576170d01dc))
* make no payment due while nothing is owed on collected loans ([3af91a2](https://github.com/pentacore/home-checker/commit/3af91a230969ee0d2e54bb8ea7d8bde0b770e488))
* refuse changes that leave another loan without its lowest amount ([dd70357](https://github.com/pentacore/home-checker/commit/dd70357c763eac4231508d224654f725044dc975))
* say how to undo a move that is paid on ([7df115d](https://github.com/pentacore/home-checker/commit/7df115dfb673100df12c021b979ca2e7f67ea1db))
* say more exactly what is wrong with loans that start later ([05eeab0](https://github.com/pentacore/home-checker/commit/05eeab0d4bd40392e3e84773e0d2cf5b50a1656f))

### Features

* add collected loans to the API and MCP ([70fbabf](https://github.com/pentacore/home-checker/commit/70fbabf531c2a485df37a01612488616589fbedf))
* add the pages for collected loans ([d8d2530](https://github.com/pentacore/home-checker/commit/d8d25309f02987695216ae5f100ea4a400ca2021))
* move debts into collected loans ([1235658](https://github.com/pentacore/home-checker/commit/123565848cfc69919705b3b045aa85abdba6306a))
* project loans that are paid together ([14fbb9b](https://github.com/pentacore/home-checker/commit/14fbb9b2746da43c406edf01cf7f15ae7a311ef9))
* store loans that are paid together ([0e7a49b](https://github.com/pentacore/home-checker/commit/0e7a49beb09651f45ce63529ed10a82f0e8ae983))

# [2.7.0](https://github.com/pentacore/home-checker/compare/v2.6.0...v2.7.0) (2026-12-26)

### Bug Fixes

* do not compare months that differ in whether the ledger counts ([8f1036a](https://github.com/pentacore/home-checker/commit/8f1036a26c569c2133364bcdf62a8322673d9658))
* keep the values of a row out of the errors of the database ([c9a9ee0](https://github.com/pentacore/home-checker/commit/c9a9ee07b5a8564921b51641952083b5949fdc05))

### Features

* add a category where one is chosen ([37534c0](https://github.com/pentacore/home-checker/commit/37534c0d1a32536ccf00fe8d910a6738c807563e))

# [2.6.0](https://github.com/pentacore/home-checker/compare/v2.5.0...v2.6.0) (2026-12-26)

### Bug Fixes

* do not tell in the history that an entry was a private expense ([f3100ac](https://github.com/pentacore/home-checker/commit/f3100ac9ed5fb03a1ffd07adbddbcbd276926c33))
* drop the category relations that nothing reads ([6828485](https://github.com/pentacore/home-checker/commit/68284853581cf291b71009341db0f960919fc39b))
* drop unsaved categories when another person signs in ([9ec1d13](https://github.com/pentacore/home-checker/commit/9ec1d1358daf771a2b8f4deae1a1b82965f499d0))
* finish saving a category when the page is left ([b8e5780](https://github.com/pentacore/home-checker/commit/b8e57802d4e23f563c43f5b54b8e7426440c5399))
* keep what was chosen in the expense form ([20c8095](https://github.com/pentacore/home-checker/commit/20c8095f9ea57c30e9b7894ca171edce4877e6c2))
* list the entries of a month from before the upgrade without a needless copy ([c02a206](https://github.com/pentacore/home-checker/commit/c02a2064504b07e1a0e988dc51c612c382eb5e50))
* mark a month without a figure for everyone who shares it ([e43f570](https://github.com/pentacore/home-checker/commit/e43f570180296bb187af217952fcb9d9f85339ec))
* never send a waiting save as the next person ([e32bf63](https://github.com/pentacore/home-checker/commit/e32bf63452ec846e6b099aa3d60fd0cc59ddfaa7))
* never share again by answering ([4891723](https://github.com/pentacore/home-checker/commit/4891723d3f9aff17ba6199dc55074ba09c6ea8e9))
* save when the browser has only lost its sign-in mark ([afc608f](https://github.com/pentacore/home-checker/commit/afc608f73d6ee5bffe2b1de41e8910d4912c052b))
* say that a month from before the upgrade does not count the ledger ([5e9e001](https://github.com/pentacore/home-checker/commit/5e9e001e2b0c0b4f9b15c2bb5b79cd1456178bce))
* say when a save was not sent because of a new sign-in in another window ([568ce77](https://github.com/pentacore/home-checker/commit/568ce7711ed8e23ab464221df980f20a82ec5b21))
* share an expense whose card does not count that day ([47b42c6](https://github.com/pentacore/home-checker/commit/47b42c638921ee5aed95ee5c0e7563578f98a714))
* take a category id sent as text ([745a295](https://github.com/pentacore/home-checker/commit/745a295c1c7fd34b6a33572ffbcee10c7fe64604))
* take no answer about the expenses for a yes ([90c7afa](https://github.com/pentacore/home-checker/commit/90c7afa8954ebd8bf7418c2318ebc6613f9c6ab7))

### Features

* add categories for costs and the ledger ([f2c5e3f](https://github.com/pentacore/home-checker/commit/f2c5e3fa9e3cf1cb2111f460298d123a6659334a))
* add expenses and the overview to the API and MCP ([8d9b925](https://github.com/pentacore/home-checker/commit/8d9b925c0a29318da9ac8fcdbb1a3fa73f85a669))
* add the page for expenses ([f585110](https://github.com/pentacore/home-checker/commit/f58511054e09fa643f33cb7b2e0565d59cc49d5a))
* choose categories and show the household's costs by category ([b391392](https://github.com/pentacore/home-checker/commit/b391392aa1d9f6aa3402ad1a26d8885fadfa0b31))
* count expenses in the months ([7f5af72](https://github.com/pentacore/home-checker/commit/7f5af729f3c84c7ccb01434ae991ac4bf2e803e4))
* store personal expenses ([22a8284](https://github.com/pentacore/home-checker/commit/22a82847c0d2d0e9b6c13a8be328b999ddf68294))
* work out where the money goes ([56e2e44](https://github.com/pentacore/home-checker/commit/56e2e442480dc6dae7b0b736d94e08ddc9883bd4))

# [2.5.0](https://github.com/pentacore/home-checker/compare/v2.4.0...v2.5.0) (2026-12-25)

### Bug Fixes

* be truthful about what a shared debt tells, and about a debt too large to go on with ([1854e21](https://github.com/pentacore/home-checker/commit/1854e21432ee6246a6d47e067b45f41d300b4570))
* compare a card in use without a last payment ([1e8cb55](https://github.com/pentacore/home-checker/commit/1e8cb559bdc81baeffed40fe588064e91f6ccd32))
* follow the server on when a debt is over, and mend its forms ([73e61a4](https://github.com/pentacore/home-checker/commit/73e61a413abe376090e328dcad236b7e5f9e271f))
* need no exchange rate for a line of nothing ([47cd261](https://github.com/pentacore/home-checker/commit/47cd2618ba3081aa1a4bdab5882bccb7ed09515c))
* say when the last payment of a debt is made, and sort the lines of debts ([ce1b268](https://github.com/pentacore/home-checker/commit/ce1b2682bc495d6d267af0d69ddf5724cb701e26))
* word what an ended card still owes ([7b8a388](https://github.com/pentacore/home-checker/commit/7b8a388925b54497139c1f16b14c1fedbbfc9c9c))

### Features

* add personal debts to the API and MCP ([abf5a17](https://github.com/pentacore/home-checker/commit/abf5a1703f17faeef470cf4a2c3c92abbcc3fd32))
* add the pages for personal debts ([beb3a4f](https://github.com/pentacore/home-checker/commit/beb3a4ff3b8c83a9c8921839188249f586b1be36))
* count personal debts in the months ([cd61a98](https://github.com/pentacore/home-checker/commit/cd61a98a329d0c5a11ed9924aa5be4b7f9d710fc))
* project a personal debt ([3b28383](https://github.com/pentacore/home-checker/commit/3b28383e7955246874100ef6f53eec0c77d88696))
* store personal debts ([80d1c4a](https://github.com/pentacore/home-checker/commit/80d1c4aadd803e25fd18807f3ace56777544f43e))

# [2.4.0](https://github.com/pentacore/home-checker/compare/v2.3.0...v2.4.0) (2026-12-25)

### Features

* sort the personal payments and month lines by date, amount or name ([970bf09](https://github.com/pentacore/home-checker/commit/970bf09d5a9f76800268a77b51902fc1d78508ee))

# [2.3.0](https://github.com/pentacore/home-checker/compare/v2.2.0...v2.3.0) (2026-12-25)

### Features

* show the running version in the sidebar ([bdf2fad](https://github.com/pentacore/home-checker/commit/bdf2fad63a2601bcb0d4306b9c33aa46ab1f8117))

# [2.2.0](https://github.com/pentacore/home-checker/compare/v2.1.1...v2.2.0) (2026-12-25)

### Bug Fixes

* name the months in the utility statistics ([5e189d4](https://github.com/pentacore/home-checker/commit/5e189d4520bba9f41f6a2f555388abcaeefb79dc))

### Features

* give every member a private page with what is left each month ([b09061e](https://github.com/pentacore/home-checker/commit/b09061e6071cb614150596b356682d8112c6a60c))

## [2.1.1](https://github.com/pentacore/home-checker/compare/v2.1.0...v2.1.1) (2026-12-25)

### Bug Fixes

* let the release build again with a verification test that cannot hit its own user ([5e7d775](https://github.com/pentacore/home-checker/commit/5e7d7752c26f11a4cd327df5a7e044ebcb6437a9))

# [2.1.0](https://github.com/pentacore/home-checker/compare/v2.0.0...v2.1.0) (2026-12-25)

### Features

* show a utility's use in the month it was used ([466ade8](https://github.com/pentacore/home-checker/commit/466ade88eb878dff4a70470197d9557aa0b486b5))

# [2.0.0](https://github.com/pentacore/home-checker/compare/v1.2.0...v2.0.0) (2026-12-25)

### Bug Fixes

* end every sign-in and reset link left from before ([82966f4](https://github.com/pentacore/home-checker/commit/82966f4c75d544f33a00d4fae2d98e781f0a63f9))
* keep a chosen password and its link from being undone ([c794ad7](https://github.com/pentacore/home-checker/commit/c794ad75e649fdcc48d06c8e96dba3c00e91b0a2))
* keep received transfers from changing with someone else's contribution ([8e36f9e](https://github.com/pentacore/home-checker/commit/8e36f9e5fb6395376ff4cd25b162a5008872ef99))
* keep refusing months from before the first income ([54e6341](https://github.com/pentacore/home-checker/commit/54e6341c84a3d1161e656d64631e386aaf8bfb32))
* polish the pages for several people ([7bc8e40](https://github.com/pentacore/home-checker/commit/7bc8e408df831251357b9170dedcad67e08e8a23))
* refuse a payer change that leaves no income to share by ([b6bba9f](https://github.com/pentacore/home-checker/commit/b6bba9fd10b433c310a8a5304c320bed6444d97c))
* refuse a second account for the same address in capitals ([bab5e46](https://github.com/pentacore/home-checker/commit/bab5e4633efef9300c3a1970f8f063b5b2ecbec7))
* say what was refused and copy the link without https ([5bf12fe](https://github.com/pentacore/home-checker/commit/5bf12fe3a2f1caae3ea468467683b799eed30bfe))
* show a contributor their own amount when the month is not ready ([1710bc1](https://github.com/pentacore/home-checker/commit/1710bc10f71c484e1ac0cdd416bdf0a4737f7ba7))
* sign out other browsers when the password is changed ([25dcbb4](https://github.com/pentacore/home-checker/commit/25dcbb4fc3248700ba48da0417f9d4864b6111d2))
* start an old payer's share from the start and cap the last month of a deactivated member ([78b51c0](https://github.com/pentacore/home-checker/commit/78b51c09960c14a35608141c011d6af2b34e1aa1))
* stay signed in after changing the password ([4245d6d](https://github.com/pentacore/home-checker/commit/4245d6de763b345417535718f71ec26c9d3ddb20))
* store times with the app's time zone ([796b897](https://github.com/pentacore/home-checker/commit/796b8972fbe5efed5e78e585754a49e03fc27446))
* update pki-framework to 1.6.5 for a security advisory ([6b86c72](https://github.com/pentacore/home-checker/commit/6b86c727188623860f181bcf7e8a1aec6e54fe1b))
* word equal shares for any number of people ([7ab93cf](https://github.com/pentacore/home-checker/commit/7ab93cf9e8148360c71248d90763bee1e3ee05e8))

### Features

* add, change and deactivate members ([dcd015e](https://github.com/pentacore/home-checker/commit/dcd015e19ecb957387def42f1b81bc2e8a0b8a85))
* calculate a month for any number of people ([0928de7](https://github.com/pentacore/home-checker/commit/0928de722707942cd9b74738c4066e0b5269ca1b))
* divide the sidebar into sections ([bfe35cb](https://github.com/pentacore/home-checker/commit/bfe35cba8465ecc508a7c3efe7ce1c8efe712b15))
* give contributors access to their own part only ([f4ee3d8](https://github.com/pentacore/home-checker/commit/f4ee3d8bcd4b2d34963c036c6b7dd392110bbcd9))
* give contributors their own home page and ledger ([f1bedb3](https://github.com/pentacore/home-checker/commit/f1bedb3f5049aa4ebfb75644b00379cd4a53cb91))
* let members choose their password with a one-time link ([939e9e2](https://github.com/pentacore/home-checker/commit/939e9e214573d9ea97b44ae4993815d72fbffce6))
* manage the members of the household in the app ([659c51a](https://github.com/pentacore/home-checker/commit/659c51a646d2051251fb47656fe1d19e1809e718))
* refuse a month whose parts and people disagree ([548789d](https://github.com/pentacore/home-checker/commit/548789d6aee872089f63ae7beb9bda068dffcb0d))
* set what each member contributes ([2931f4c](https://github.com/pentacore/home-checker/commit/2931f4c2434219d2293467df449399c52120f915))
* show and change each person's transfer of a month ([c0da787](https://github.com/pentacore/home-checker/commit/c0da787bf2954a1c393988491fd8c08f4c50790b))
* show statistics for each person ([55e09ef](https://github.com/pentacore/home-checker/commit/55e09efbd1ca84a5c9c0f41bf9861767281bc47f))
* store contributions, roles and the people of a month ([d6be3c0](https://github.com/pentacore/home-checker/commit/d6be3c0896238afd6f209be82b6225973e4c855a))

### BREAKING CHANGES

* a month returns "transfers" and its lines "shares" instead of the partner's figures, PATCH months/{month} is replaced by PATCH months/{month}/transfers/{member}, and partner_rounding is renamed transfer_rounding.

# [1.2.0](https://github.com/pentacore/home-checker/compare/v1.1.0...v1.2.0) (2026-12-23)

### Features

* show the electricity subtotal and the price paid per kWh ([97d4388](https://github.com/pentacore/home-checker/commit/97d4388bbed4938634d29d43a10c8b65b1ba5e98))

# [1.1.0](https://github.com/pentacore/home-checker/compare/v1.0.0...v1.1.0) (2026-12-23)

### Features

* answer on extra host names listed in TRUSTED_HOSTS ([ba0be0a](https://github.com/pentacore/home-checker/commit/ba0be0a00acc34fbfd4bc534f6b6ff681a24ac6c))

# 1.0.0 (2026-12-23)

### Bug Fixes

* add security headers and close the starter leftovers ([1031d79](https://github.com/pentacore/home-checker/commit/1031d79c45a6e918d180398071e233a66cecddb8))
* allow an income only in the household base currency ([bfbd128](https://github.com/pentacore/home-checker/commit/bfbd128512e411781851265f10a7b66cf7cbff06))
* anchor request regexes with D and bound item dates to years from 1000 ([6268ee6](https://github.com/pentacore/home-checker/commit/6268ee66f2b6158492bfc02cabb2e52a3985d002))
* answer 403 for a token with null abilities ([218b577](https://github.com/pentacore/home-checker/commit/218b577cac6f01988d02ae8e6f2a3dc2466a74e4))
* answer a missing record with a plain not found and a unique race with 409 on the api ([55c3126](https://github.com/pentacore/home-checker/commit/55c3126343c992cbb90a228d5c55a034d8a7e9f7))
* answer api calls in the locale of the authenticated user ([6bf495e](https://github.com/pentacore/home-checker/commit/6bf495eca06bb0a0134ec6093710aa9ff13e3fb5))
* ask for the password before the profile is changed ([e703a50](https://github.com/pentacore/home-checker/commit/e703a5065209a5c190ef597ca8eefa6ea87490bb))
* base amortisation crossings on the counting valuation and flag incomplete generations ([66cef93](https://github.com/pentacore/home-checker/commit/66cef93379bbf24228a486dccede88d6ded6e048))
* bump guzzle to 8.8.1 ([fabd3d3](https://github.com/pentacore/home-checker/commit/fabd3d3a9a804d60660d159b457a6f8eaedd614e))
* cast validated ledger ids and amounts to integers ([806564d](https://github.com/pentacore/home-checker/commit/806564da20b4b523254bf9c6ca2859fd333e0eac))
* clean up the invoice import minors ([3387d9f](https://github.com/pentacore/home-checker/commit/3387d9f89ba7695ec1cb9fd3868a7c405b658414))
* clean up the mortgage minors and mark lines set from the bank figures ([ad3bbe7](https://github.com/pentacore/home-checker/commit/ad3bbe747c512998d5e2e451c4e168486a5891ff))
* clear what the AI read when an invoice is discarded ([2027092](https://github.com/pentacore/home-checker/commit/2027092881747a05d038f6bb708b30a06da8ae04))
* **deps:** update openspout and commonmark for their security advisories ([8d476d3](https://github.com/pentacore/home-checker/commit/8d476d300edb4ffa184eb58fb78e62b2c3024d7d))
* do not cache a stand-in rate for today or future dates ([54a3178](https://github.com/pentacore/home-checker/commit/54a3178e32b06bb29b92cd71ac43810f320d97da))
* enforce version immutability and audit version deletion ([d9089ef](https://github.com/pentacore/home-checker/commit/d9089ef268339fece4b5ea2489a81948896bc09f))
* flag a month whose totals wait on a currency conversion ([c1d9b6e](https://github.com/pentacore/home-checker/commit/c1d9b6e132a5afebc4abc74f3d7ba5c0fe0041a6))
* give a one-off line without a group a locale-neutral group name ([44eb3f0](https://github.com/pentacore/home-checker/commit/44eb3f00056bc84026213dfae6d0e935250a0f68))
* harden the audit trail tests and morph map ([df03191](https://github.com/pentacore/home-checker/commit/df03191b2d230d1d82946cd1bdcadf2d69fd9261))
* keep real figures out of the repository and report skipped sheet columns ([71d37bb](https://github.com/pentacore/home-checker/commit/71d37bb670fb84c238d5e9dd4395fef2202918af))
* keep the invoice job within the queue retry window and survive a down queue ([8f9b9f9](https://github.com/pentacore/home-checker/commit/8f9b9f9172190e33a3fd0fce41c895f3fc34a866))
* keep the invoice note within the line limit and round the deviation ([fa087da](https://github.com/pentacore/home-checker/commit/fa087da46cef99db4192e26f7aa07a93752f89ec))
* keep the ledger dialog usable while the currency is being typed ([7558a5b](https://github.com/pentacore/home-checker/commit/7558a5bf096a8340ef35670f2afedb30d8ab07c8))
* let corrected bank actuals and baseline edits reach open loan lines ([5b2e729](https://github.com/pentacore/home-checker/commit/5b2e729018ca0e3fbe5966f0a85104d4205bc196))
* let only a personal access token authenticate the MCP server ([73e4fb1](https://github.com/pentacore/home-checker/commit/73e4fb15126af3f281cf6e4f53a22736851aa40a))
* lock ledger writes and contact deletes ([94b2a42](https://github.com/pentacore/home-checker/commit/94b2a42bf619fa46e6187c209b33c1407aa14b28))
* lock the household first, cap the mortgage's rows and refresh months under their locks ([2ff42a3](https://github.com/pentacore/home-checker/commit/2ff42a3021b6e5618775ebd682287dc59faf7b07))
* mark the tools that call the exchange rate source as open world ([d675849](https://github.com/pentacore/home-checker/commit/d6758493c76f5e11d1ba4dc52f5acb2be54ca771))
* pin the redis extension in the production image ([457e95b](https://github.com/pentacore/home-checker/commit/457e95b67807ad1a03c558dfa70ef9343a94d177))
* prove the invoice confirm refusal and guard against a double submit ([935111b](https://github.com/pentacore/home-checker/commit/935111bb332508da8a06f4713e9ae743f8beff23))
* read swedish invoices more carefully ([bef9115](https://github.com/pentacore/home-checker/commit/bef9115d315bb94755a1677450b0c95ab2ac66e5))
* reconcile the overview with the month page and reject invalid utf-8 input ([d3ae332](https://github.com/pentacore/home-checker/commit/d3ae332911b980eef9fad1b6ea668bdf20522082))
* refresh later open months when a utility reading is saved or imported ([239d638](https://github.com/pentacore/home-checker/commit/239d638cb68fcdc01ad2279919a9594631dedf1f))
* refresh open months when an income is added ([8194647](https://github.com/pentacore/home-checker/commit/8194647dcd6d81bd58187a72c036389e8bc9640b))
* refuse ambiguous invoice amounts and stop logging provider messages ([ac16c85](https://github.com/pentacore/home-checker/commit/ac16c859f2f301901e16b07adbd43fe449a96c6c))
* refuse amounts that overflow once converted to the base currency ([143af32](https://github.com/pentacore/home-checker/commit/143af3267057eb7b79633897c00578628354d596))
* refuse integer lookalikes in assumptions and keep reads read-only ([ee320af](https://github.com/pentacore/home-checker/commit/ee320aff80847c687939b15c8f7bac7499aa148c))
* refuse list days before 2000 and incomes from year 0 ([fc374f4](https://github.com/pentacore/home-checker/commit/fc374f4e3e849599270c579d38e16c4f61c7c737))
* refuse sheet imports that overlap existing months, end before the sheet or ignore the income in force ([3f0109b](https://github.com/pentacore/home-checker/commit/3f0109b9df15be3722966a1805aecf23f516587c))
* require an explicit ability on api tokens, not the wildcard ([f7f147f](https://github.com/pentacore/home-checker/commit/f7f147f0b5c2f4a14770cf1e69b100f4dac239bc))
* resolve invoice confirmation defaults under the lock ([9793cd6](https://github.com/pentacore/home-checker/commit/9793cd67100615b2976f2cfb609ae04a4bc5d9a2))
* say the AI provider is the installation's and say it in the settings too ([27ebf50](https://github.com/pentacore/home-checker/commit/27ebf506ab9fe7460e465eed1f090af419ac3751))
* serve the invoice pdf without a sandbox policy ([1d2fa28](https://github.com/pentacore/home-checker/commit/1d2fa28f88444a56a255d63343d52b08e764eea7))
* show base-currency audit amounts in the base currency ([0adf80e](https://github.com/pentacore/home-checker/commit/0adf80e1159c97d143ccc6f3e2af5925042ea08f))
* strip null bytes from input ([e86200d](https://github.com/pentacore/home-checker/commit/e86200da0d8d9aa2b5f52922a53c50abaa3cb450))
* surface loan line errors and reconcile yearly lump sums ([95b5648](https://github.com/pentacore/home-checker/commit/95b5648a36db023424c623dacddf481e2e1b7eb3))
* tidy the statistics page and its tests ([1433087](https://github.com/pentacore/home-checker/commit/1433087e73a1e73b540c98ad6f01c6303f675dde))
* translate the rate unavailable message ([6b972a8](https://github.com/pentacore/home-checker/commit/6b972a8d0240f64dfa4a29e97a1663ebaa0140e8))
* trust only the forwarded scheme and address, and only APP_URL's host ([18cb771](https://github.com/pentacore/home-checker/commit/18cb7714498ff85a169eb38fa95b4b0ddaadc427))
* validate known currency codes ([2e0f123](https://github.com/pentacore/home-checker/commit/2e0f12353ee1ba8528db08799bc7469eb57ca30c))
* validate list cursors before the paginator reads them ([6d69140](https://github.com/pentacore/home-checker/commit/6d69140ada8bc3fd14eeeed296720cac11d4d0b1))
* verify the email of members added by the command ([5e7534a](https://github.com/pentacore/home-checker/commit/5e7534a0e0cabe8f0a6935a27e47fa12a6007b51))
* wait for PostgreSQL over TCP in the image smoke test ([8537b63](https://github.com/pentacore/home-checker/commit/8537b63a22c7a487544fcd8f34586168e59ebc42))
* word the 12-month forecast horizon as 1 year ([7918508](https://github.com/pentacore/home-checker/commit/791850840c1e2fe8659a22078fc47be2c24d312d))

### Features

* add api v1 skeleton ([e073072](https://github.com/pentacore/home-checker/commit/e073072f45afaf449db26852e8a3e9e64f919da5))
* add app shell and settings ([e70bc2d](https://github.com/pentacore/home-checker/commit/e70bc2d0608368dcc4327605375f3071e1fc6a53))
* add contacts to the api ([277f417](https://github.com/pentacore/home-checker/commit/277f417189cc48a4efc528ae6071923a230e1666))
* add cost groups and cost items ([022ed9a](https://github.com/pentacore/home-checker/commit/022ed9a44666e2db90319cde62ed8636f2cbc637))
* add cost item versions and the rule book ([0ec7e53](https://github.com/pentacore/home-checker/commit/0ec7e536a76df7b5c74cb77cff3fdc501a346fd1))
* add en and sv localization ([9b359c5](https://github.com/pentacore/home-checker/commit/9b359c54eb174c614a4a93fe9f5d88742435175f))
* add exchange rate conversion ([4b1df6b](https://github.com/pentacore/home-checker/commit/4b1df6b6779bf0b7b401117ca156bffb97b81984))
* add household, members and income share ([8a65f0c](https://github.com/pentacore/home-checker/commit/8a65f0c5dab8784981b9d97c65425c6f2644ffbf))
* add invoice extraction ([1e79834](https://github.com/pentacore/home-checker/commit/1e79834b7f81f0520a66df56d23f12412bed5a66))
* add invoice review and confirmation ([58ab85b](https://github.com/pentacore/home-checker/commit/58ab85bd06facb91e2ff537ac345f08e2d3951f2))
* add invoice uploads, the extraction job and the import api ([0272dbd](https://github.com/pentacore/home-checker/commit/0272dbd3f50c3f76ff465b5666187f4e2d63d09e))
* add MCP server ([9d794c9](https://github.com/pentacore/home-checker/commit/9d794c900402ef217f230867b8359cbeb123bdc7))
* add Money value object ([74f2dbd](https://github.com/pentacore/home-checker/commit/74f2dbd8cc43e2f4e4906f2d9ac3b526a40c5405))
* add month lines, funding from savings, transfer override, close and reopen ([a8953e4](https://github.com/pentacore/home-checker/commit/a8953e4df5b07c7bad34372f368f98d2aea4b40b))
* add mortgage actuals and link the loan line ([844a456](https://github.com/pentacore/home-checker/commit/844a45628e47b922087443329fd82f2a28ab51b8))
* add mortgage projections and scenarios ([c775035](https://github.com/pentacore/home-checker/commit/c775035dfb85dd155702895526bfa27d519fd8ef))
* add stored months, opening, refresh and the open-months command ([e346616](https://github.com/pentacore/home-checker/commit/e34661627b1ee12f70cb42e1f6ea070d20650d13))
* add the amortisation requirement and advice ([3b72638](https://github.com/pentacore/home-checker/commit/3b72638f2c809afc26b7da1c8e1935fc68b95af4))
* add the audit trail ([dcf5bc0](https://github.com/pentacore/home-checker/commit/dcf5bc05a0010fc756d1b8223089ea832d369a3d))
* add the costs and utilities pages ([e812d5d](https://github.com/pentacore/home-checker/commit/e812d5dbb54d6f9faeb8917a3be58aaa58ca78ab))
* add the dashboard and month pages ([e268014](https://github.com/pentacore/home-checker/commit/e26801412df64507e247790ddb5c14a489c4c2c4))
* add the forecast and history pages ([5186fc0](https://github.com/pentacore/home-checker/commit/5186fc023fca77a6f59bde604c04de8428f1e7b8))
* add the invoice import pages ([abc1c32](https://github.com/pentacore/home-checker/commit/abc1c323b582705c3c1c6cc1557d15d0567908ae))
* add the ledger api and mcp tools ([02d8375](https://github.com/pentacore/home-checker/commit/02d8375e6d78ecef50b3753b1ffafb726a0bf0aa))
* add the ledger domain ([dc24cce](https://github.com/pentacore/home-checker/commit/dc24cce64524a8e75a047ab27685e0577cd87376))
* add the ledger page ([45f301e](https://github.com/pentacore/home-checker/commit/45f301ee80c9eaa5afbba73662c3ee4db44b5a50))
* add the mortgage page and the chart component ([52140fd](https://github.com/pentacore/home-checker/commit/52140fd20ada622a8d7e78c1fa4f200e8fc32841))
* add the one-off sheet import ([1b631ca](https://github.com/pentacore/home-checker/commit/1b631caea0df1a8cbfe0cdf780f31b25f3a09cca))
* add the production image and the CI workflow ([3c0a139](https://github.com/pentacore/home-checker/commit/3c0a139f273553bc5d3d7f9c0f315c3616e90ea2))
* add the property, mortgage, parts and terms ([3d3e77b](https://github.com/pentacore/home-checker/commit/3d3e77b662bf812eb630124bc18e73133a7925e0))
* add the split calculator, month planner and forecast ([8f9b267](https://github.com/pentacore/home-checker/commit/8f9b267b820bdde31eec0c1cd15b8c2c5dc316b1))
* add the statistics api ([dcfea46](https://github.com/pentacore/home-checker/commit/dcfea46c8828876094ff1a162abc29ffea8a5723))
* add the statistics page ([90cf159](https://github.com/pentacore/home-checker/commit/90cf1599429a766b937dbc8eef1fa23c0cd5671f))
* add utility readings, calculators and the estimator ([75572e7](https://github.com/pentacore/home-checker/commit/75572e73a4f4a1b7d023d45c6a871157999d2827))
* delete a mistaken member income ([a5b94c7](https://github.com/pentacore/home-checker/commit/a5b94c79b1037736adfe3f5c5960ecfdbf56853f))
* limit the api, mcp and invoice imports, and let tokens expire ([55a8b31](https://github.com/pentacore/home-checker/commit/55a8b3146436d20f338519816274b20ca60e14c2))
* remove account deletion and keep the email verified when it changes ([c1c5fe2](https://github.com/pentacore/home-checker/commit/c1c5fe274eecf421bf981f2bad59ac2505b1faf9))
* require the create ability as well as update to confirm an invoice import ([ab52cda](https://github.com/pentacore/home-checker/commit/ab52cdad38477bd9aab394c9ebcffbd4a395157d))
* set the sheet's group columns against the imported lines ([f582918](https://github.com/pentacore/home-checker/commit/f582918e4198462f3de96f080f5e8364dcb708ea))
* trust the reverse proxy named in TRUSTED_PROXIES ([19f24bc](https://github.com/pentacore/home-checker/commit/19f24bc16408cd663b3e64a1c70a2dbe23a49e4e))
