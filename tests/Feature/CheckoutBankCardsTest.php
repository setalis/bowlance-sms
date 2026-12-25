<?php

it('показывает реквизиты обеих карт в чекауте', function () {
    $response = $this->get(route('home'));

    $response->assertSuccessful();

    $response->assertSee('Bank of Georgia');
    $response->assertSee('GE05BG0000000539887879');
    $response->assertSee('GE05 BG00 0000 0539 8878 79');
    $response->assertSee('VLADYSLAV KRAVCHENKO');

    $response->assertSee('TBC Bank');
    $response->assertSee('GE06TB7727445064300131');
    $response->assertSee('GE06 TB77 2744 5064 3001 31');
    $response->assertSee('DARYNA YAKOVENKO');
    $response->assertDontSee('VASYL CHENKOV');
    $response->assertDontSee('VASILY CHENKOV');
    $response->assertDontSee('GE23TB7836445064400008');
    $response->assertDontSee('GE26TB7836436010100048');
});
