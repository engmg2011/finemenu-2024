<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\UsesSqliteBusinessSchema;
use Tests\TestCase;

/** A user's contacts (phones, addresses) are only reachable by that user. */
class ContactAccessTest extends TestCase
{
    use UsesSqliteBusinessSchema;

    private User $me;
    private User $other;
    private Contact $mine;
    private Contact $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusinessSchema();
        $this->other = $this->makeUser('other@test.dev', null);
        $this->me = $this->makeUser('me@test.dev', null);
        $this->theirs = Contact::create(['contactable_type' => User::class, 'contactable_id' => $this->other->id,
            'key' => 'phone', 'media' => 'phone', 'value' => 'their-number']);
        // id equal to my user id would hide the old positional-argument bug, so add padding
        Contact::create(['contactable_type' => User::class, 'contactable_id' => $this->other->id,
            'key' => 'pad', 'media' => 'x', 'value' => 'x']);
        $this->mine = Contact::create(['contactable_type' => User::class, 'contactable_id' => $this->me->id,
            'key' => 'phone', 'media' => 'phone', 'value' => 'my-number']);
        Sanctum::actingAs($this->me, [], 'sanctum');
    }

    private function url(string $path = ''): string
    {
        return "/api/users/{$this->me->id}/contacts" . $path;
    }

    public function test_lists_and_shows_only_own_contacts(): void
    {
        $ids = collect($this->getJson($this->url())->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->mine->id], $ids);
        $this->getJson($this->url("/{$this->mine->id}"))->assertOk()->assertJsonPath('value', 'my-number');
        $this->getJson($this->url("/{$this->theirs->id}"))->assertNotFound();
    }

    public function test_cannot_delete_or_take_over_someone_elses_contact(): void
    {
        $this->postJson($this->url("/{$this->theirs->id}/delete"))->assertNotFound();
        $this->postJson($this->url('/set'), ['contacts' => [
            ['id' => $this->theirs->id, 'key' => 'phone', 'media' => 'phone', 'value' => 'hijacked'],
        ]])->assertNotFound();
        $fresh = $this->theirs->fresh();
        $this->assertSame('their-number', $fresh->value);
        $this->assertSame($this->other->id, (int) $fresh->contactable_id);
    }

    public function test_deletes_own_contact(): void
    {
        $this->postJson($this->url("/{$this->mine->id}/delete"))->assertOk();
        $this->assertNull($this->mine->fresh());
    }
}
