<?php

namespace Demo\D33Escaped;


// @ D33 SC-5 / R2-2: double-quoted hex/uppercase-hex/unicode escapes hide short class name from raw-text match()
new ("Demo\\Net\\\x45ndpoint")(anonymous: true);
("Demo\\Net\\\u{45}ndpoint")::connect('http://escaped.example', insecure: true);
new (/* c */ "Demo\\Net\\\X45ndpoint")(anonymous: true);
