<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Tests\Support\ApiTestCase;

/** Einzeilige Felder nehmen keine Steuerzeichen an, Beschreibungen dürfen Zeilenumbrüche haben (Issue 69). */
final class ControlCharactersTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createStation();
        $this->login($this->createUser());
    }

    public function testSingleLineFieldRefusesLineBreaksAndControlCharacters(): void
    {
        foreach (["Neu\nEintrag", "Neu\rEintrag", "Neu\tEintrag", "Neu\x00Eintrag", "Neu\x1bEintrag"] as $name) {
            $body = $this->json('PATCH', '/api/stations/visador', ['name' => $name]);
            $this->assertStatus(422, bin2hex($name));
            self::assertStringContainsString('Steuerzeichen', $body['error']['message']);
        }
        $this->json('PATCH', '/api/stations/visador', ['name' => 'Radio Visador – größer']);
        $this->assertStatus(200);
    }

    public function testMultilineFieldKeepsLineBreaksButRefusesOtherControlCharacters(): void
    {
        $show = $this->json('POST', '/api/stations/visador/shows', ['name' => 'Morgen', 'description' => "Zeile eins\nZeile zwei"]);
        $this->assertStatus(201);
        self::assertSame("Zeile eins\nZeile zwei", $show['description']);
        $this->json('POST', '/api/stations/visador/shows', ['name' => 'Abend', 'description' => "Te\x00xt"]);
        $this->assertStatus(422);
    }
}
