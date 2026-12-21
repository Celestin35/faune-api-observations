<?php

namespace Tests\Feature;

use App\Jobs\ImportObservationsJob;
use App\Models\CollectionCoverage;
use App\Models\DataCollection;
use App\Models\ExternalFetchJob;
use App\Models\ImportJob;
use App\Models\MonitoringRule;
use App\Models\Observation;
use App\Models\Taxon;
use App\Models\User;
use App\Services\Biodiversity\SearchDefinitionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\InteractsWithAccounts;
use Tests\TestCase;

final class BiodiversityOwnershipTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    public function test_private_lists_statistics_and_detail_routes_are_scoped_even_for_administrators(): void
    {
        $owner = $this->account('proprietaire');
        $other = $this->account('administrateur', User::ROLE_ADMIN);
        $taxon = Taxon::create(['scientific_name' => 'Milvus migrans', 'rank' => 'species']);
        [$collection, $rule, $import] = $this->resources($taxon, $owner->id);
        [$otherCollection] = $this->resources($taxon, $other->id);
        $observation = $this->observation();
        $collection->observations()->attach($observation, ['attached_at' => now()]);
        $rule->observations()->attach($observation, ['detected_at' => now()]);
        $personal = $this->observation();
        $personal->owners()->attach($other);

        $this->signInAs($other);
        $this->getJson('/api/collections')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $otherCollection->id);
        $this->getJson('/api/monitoring')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/imports')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/panels/feed')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/observations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $personal->id);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('observations', 1)
            ->assertJsonPath('active_monitoring', 1)->assertJsonPath('running_imports', 1);

        foreach ([
            "collections/{$collection->id}", "collections/{$collection->id}/observations",
            "collections/{$collection->id}/observations/map", "monitoring/{$rule->id}",
            "monitoring/{$rule->id}/observations", "monitoring/{$rule->id}/observations/map",
            "imports/{$import->id}", "observations/{$observation->id}",
        ] as $path) {
            $this->getJson('/api/'.$path)->assertNotFound();
        }
        $this->deleteJson('/api/collections/'.$collection->id)->assertNotFound();
        $this->deleteJson('/api/monitoring/'.$rule->id)->assertNotFound();
        $this->patchJson('/api/monitoring/'.$rule->id, ['name' => 'Autre nom'])->assertNotFound();
        $this->postJson('/api/monitoring/'.$rule->id.'/sync')->assertNotFound();
        $this->patchJson('/api/imports/'.$import->id.'/cancel')->assertNotFound();
        $this->postJson('/api/imports', ['confirmed' => true, 'data_collection_id' => $collection->id])
            ->assertUnprocessable()->assertJsonValidationErrors('data_collection_id');

        $this->signInAs($owner);
        $this->getJson('/api/panels/feed')->assertOk()->assertJsonPath('data.0.id', $observation->id);
        $this->getJson('/api/observations/'.$observation->id)->assertOk();
        $this->getJson('/api/observations/'.$personal->id)->assertNotFound();
        $this->getJson('/api/imports/'.$import->id)->assertOk();
    }

    public function test_import_coverage_and_scheduled_jobs_belong_to_their_account(): void
    {
        $owner = $this->account('proprietaire');
        $inactive = $this->account('desactive');
        $inactive->forceFill(['is_active' => false])->save();
        $taxon = Taxon::create(['scientific_name' => 'Milvus migrans', 'rank' => 'species']);
        [, $rule, $import] = $this->resources($taxon, $owner->id);
        [, $disabledRule] = $this->resources($taxon, $inactive->id);
        $payload = [
            'taxon_id' => $taxon->id, 'sources' => ['gbif'],
            'date_from' => '2026-07-01', 'date_to' => '2026-07-10',
            'zone' => ['type' => 'radius', 'latitude' => 48, 'longitude' => -1.5, 'radius_km' => 30],
        ];
        $definition = app(SearchDefinitionFactory::class)->make($payload);
        CollectionCoverage::create([
            'user_id' => $inactive->id, 'taxon_id' => $taxon->id, 'source' => 'gbif',
            'zone_hash' => $definition->zoneHash(), 'covered_from' => '2026-07-01', 'covered_to' => '2026-07-10',
        ]);
        Http::fake(fn () => Http::response(['count' => 0, 'results' => [], 'usageKey' => 1]));
        $this->signInAs($owner);
        $this->postJson('/api/searches/estimate', $payload)->assertOk()->assertJsonPath('coverage_complete', false);
        Queue::fake();
        $this->postJson('/api/imports', $payload + [
            'confirmed' => true, 'user_id' => $inactive->id, 'monitoring_rule_id' => $disabledRule->id,
        ])->assertAccepted();
        self::assertSame($owner->id, ImportJob::latest('id')->firstOrFail()->user_id);
        self::assertNull(ImportJob::latest('id')->firstOrFail()->monitoring_rule_id);

        $import->update(['status' => 'completed']);
        $this->artisan('biodiversity:sync-due-monitoring')->assertSuccessful();
        Queue::assertPushed(ImportObservationsJob::class, 2);
        $this->assertDatabaseHas('import_jobs', ['user_id' => $owner->id, 'monitoring_rule_id' => $rule->id]);
        $this->assertDatabaseMissing('import_jobs', ['monitoring_rule_id' => $disabledRule->id]);
    }

    public function test_first_administrator_receives_legacy_records_without_data_loss(): void
    {
        $other = $this->account('nouveau');
        $taxon = Taxon::create(['scientific_name' => 'Milvus migrans', 'rank' => 'species']);
        [$collection, $rule, $import] = $this->resources($taxon);
        $attached = $this->observation();
        $standalone = $this->observation();
        $collection->observations()->attach($attached, ['attached_at' => now()]);
        $rule->observations()->attach($attached, ['detected_at' => now()]);
        $coverage = CollectionCoverage::create([
            'source' => 'gbif', 'zone_hash' => $collection->zone_hash,
            'covered_from' => '2026-07-01', 'covered_to' => '2026-07-10',
        ]);
        $external = ExternalFetchJob::create(['source' => 'faune-france', 'payload' => [], 'import_job_id' => $import->id]);
        $password = 'Mot de passe temporaire du test.';
        $this->artisan('biodiversity:create-admin')
            ->expectsQuestion('Nom d’utilisateur', 'admin-historique')
            ->expectsQuestion('Mot de passe', $password)
            ->expectsQuestion('Confirmer le mot de passe', $password)
            ->assertSuccessful();

        $admin = User::where('username', 'admin-historique')->sole();
        foreach ([$collection, $rule, $import, $coverage, $external] as $resource) {
            self::assertSame($admin->id, $resource->fresh()->user_id);
        }
        self::assertSame($attached->id, $collection->observations()->sole()->id);
        self::assertSame($attached->id, $rule->observations()->sole()->id);
        $this->assertDatabaseHas('user_observations', ['user_id' => $admin->id, 'observation_id' => $standalone->id]);
        $this->assertDatabaseCount('observations', 2);
        $this->artisan('biodiversity:create-admin')->assertFailed();

        $this->signInAs($other);
        $this->getJson('/api/dashboard')->assertJsonPath('observations', 0);
        $this->signInAs($admin);
        $this->getJson('/api/dashboard')->assertJsonPath('observations', 2);
        self::assertSame($admin->id, DB::table('account_settings')->value('inbound_user_id'));
    }

    private function observation(): Observation
    {
        return Observation::create(['observed_at' => now(), 'first_imported_at' => now(), 'last_seen_at' => now()]);
    }

    /** @return array{DataCollection, MonitoringRule, ImportJob} */
    private function resources(Taxon $taxon, ?int $owner = null): array
    {
        $scope = [
            'user_id' => $owner, 'taxon_id' => $taxon->id, 'zone_type' => 'radius', 'zone_hash' => 'test',
            'zone_data' => ['type' => 'radius', 'latitude' => 48, 'longitude' => -1.5, 'radius_km' => 30],
        ];
        $collection = DataCollection::create($scope + ['name' => 'Recherche privée', 'sources' => ['gbif']]);
        $rule = MonitoringRule::create($scope + [
            'name' => 'Surveillance privée', 'sources' => ['gbif'], 'window_minutes' => 60, 'frequency_minutes' => 30,
        ]);
        $import = ImportJob::create($scope + [
            'source' => 'gbif', 'status' => 'pending', 'limit' => 100, 'data_collection_id' => $collection->id,
            'date_from' => '2026-07-01', 'date_to' => '2026-07-10',
        ]);

        return [$collection, $rule, $import];
    }
}
