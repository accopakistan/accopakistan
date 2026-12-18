<?php

// Public sign-up is off by default; see config/auth.php and the LiveEditor tests.
test('public registration is disabled', function () {
    $this->get('/register')->assertNotFound();
    $this->assertGuest();
});
