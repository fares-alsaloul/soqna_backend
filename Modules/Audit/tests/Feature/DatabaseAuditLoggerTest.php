<?php

namespace Modules\Audit\Tests\Feature;

use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Audit\Models\AuditLog;
use Modules\Audit\Services\DatabaseAuditLogger;
use Tests\TestCase;

class DatabaseAuditLoggerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase seeds only on the first migration of a run; seed reference data for every test (rolled back after).
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_the_contract_resolves_to_the_database_implementation(): void
    {
        $this->assertInstanceOf(DatabaseAuditLogger::class, app(AuditLogger::class));
    }

    public function test_it_stores_actor_subject_masked_values_and_hashed_ip(): void
    {
        $actor = User::factory()->create();
        $subject = User::factory()->create();

        app(AuditLogger::class)->record(
            action: 'staff.roles.updated',
            subject: $subject,
            before: ['roles' => ['orders_officer'], 'password' => 'secret-1'],
            after: ['roles' => ['finance_staff']],
            actor: $actor,
            meta: ['reason' => 'test'],
        );

        $entry = AuditLog::query()->latest('id')->firstOrFail();
        $this->assertSame($actor->id, $entry->actor_id);
        $this->assertSame('staff.roles.updated', $entry->action);
        $this->assertSame($subject->getMorphClass(), $entry->subject_type);
        $this->assertSame($subject->id, $entry->subject_id);
        $this->assertSame('[REDACTED]', $entry->old_values['password']);
        $this->assertSame(['finance_staff'], $entry->new_values['roles']);
        $this->assertSame('test', $entry->new_values['_meta']['reason']);
        $this->assertSame(64, strlen((string) $entry->ip_hash));
    }

    public function test_an_entry_without_subject_or_actor_is_stored_as_auth(): void
    {
        app(AuditLogger::class)->record(action: 'auth.login.failed', meta: ['phone' => '+967 7** *** 123']);

        $entry = AuditLog::query()->latest('id')->firstOrFail();
        $this->assertNull($entry->actor_id);
        $this->assertSame('auth', $entry->subject_type);
        $this->assertNull($entry->subject_id);
    }
}
