<?php

namespace Tests\Feature;

use App\Models\AccessGrant;
use App\Models\AiChatConversation;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\DanaTalangan;
use App\Models\DatabaseSheetRecord;
use App\Models\DatabaseSheetSyncStatus;
use App\Models\KonsumenProgressSheetRow;
use App\Models\KonsumenProgressSyncStatus;
use App\Models\LeadMaster;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesLead;
use App\Models\User;
use App\Services\AccessGrantService;
use App\Services\AiProviderService;
use App\Services\AiToolRegistry;
use App\Services\KonsumenProgressSyncService;
use App\Services\WorkspaceAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class AiChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_br53_ai_search_customer_honors_explicit_branch_filter(): void
    {
        $branchOne = Branch::create(['name' => 'Jepara', 'code' => 'JPR', 'is_active' => true]);
        $branchTwo = Branch::create(['name' => 'Kudus', 'code' => 'KDS', 'is_active' => true]);
        $projectOne = $this->makeProject($branchOne, 'Oasis Jepara');
        $projectTwo = $this->makeProject($branchTwo, 'Oasis Kudus');
        $salesRole = Role::query()->where('slug', 'sales')->firstOrFail();
        $salesOne = User::factory()->create(['role_id' => $salesRole->id, 'branch_id' => $branchOne->id, 'password_changed_at' => now()]);
        $salesTwo = User::factory()->create(['role_id' => $salesRole->id, 'branch_id' => $branchTwo->id, 'password_changed_at' => now()]);
        foreach ([[$salesOne, $projectOne], [$salesTwo, $projectTwo]] as [$sales, $project]) {
            $sales->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
            SalesLead::create([
                'branch_id' => $project->branch_id,
                'project_id' => $project->id,
                'sales_user_id' => $sales->id,
                'lead_date' => today(),
                'customer_name' => 'Nama Sama',
                'phone' => '081234567890',
                'created_by' => $sales->id,
                'updated_by' => $sales->id,
            ]);
        }
        [, $superadmin] = $this->superadminUser();

        $result = app(AiToolRegistry::class)->execute('search_customer', [
            'query' => 'Nama Sama',
            'branch_id' => $branchTwo->id,
        ], $superadmin);

        $rows = collect($result['results'])->where('source_module', 'Lead Sales');
        $this->assertCount(1, $rows);
        $this->assertSame($branchTwo->name, $rows->first()['branch']);
    }

    public function test_br53_ai_search_customer_hides_foreign_lead_without_grant(): void
    {
        [$branch, $user, $lead] = $this->br53LeadSearchContext();

        $result = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Lead Rahasia'], $user);

        $this->assertFalse(collect($result['results'])->contains(fn (array $row): bool => ($row['customer_name'] ?? null) === $lead->customer_name));
    }

    public function test_br53_ai_search_customer_exposes_foreign_lead_with_active_sales_leads_grant(): void
    {
        [$branch, $user, $lead, $subject] = $this->br53LeadSearchContext();
        $this->grantAiLeadAccess($user, $subject);

        $result = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Lead Rahasia'], $user);

        $row = collect($result['results'])->first(fn (array $item): bool => ($item['customer_name'] ?? null) === $lead->customer_name);
        $this->assertNotNull($row);
        $this->assertSame('Lead Sales', $row['source_module']);
        $this->assertArrayNotHasKey('phone', $row);
        $this->assertArrayNotHasKey('address', $row);
        $this->assertArrayNotHasKey('nik', $row);
    }

    public function test_br53_ai_search_customer_removes_foreign_lead_after_grant_revoke(): void
    {
        [$branch, $user, $lead, $subject] = $this->br53LeadSearchContext();
        $grant = $this->grantAiLeadAccess($user, $subject);

        $this->assertTrue(collect(app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Lead Rahasia'], $user)['results'])
            ->contains(fn (array $row): bool => ($row['customer_name'] ?? null) === $lead->customer_name));

        app(AccessGrantService::class)->revoke($this->superadminUser()[1], $grant, 'Selesai');
        $result = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Lead Rahasia'], $user);

        $this->assertFalse(collect($result['results'])->contains(fn (array $row): bool => ($row['customer_name'] ?? null) === $lead->customer_name));
    }

    public function test_br70_c06_all_ai_tools_payloads_filter_personal_data(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.primary.api_key' => 'test-key']);
        $registry = app(AiToolRegistry::class);
        foreach ($registry->allowedToolNames() as $toolName) {
            Http::fake(function ($request) {
                $encoded = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
                $this->assertStringNotContainsString('1234 5678 9012 3456', $encoded);
                $this->assertStringNotContainsString('0812-3456-7890', $encoded);
                $this->assertStringNotContainsString('person@example.com', $encoded);
                $this->assertStringNotContainsString('Jalan Merdeka 10', $encoded);

                return Http::response(['choices' => [['message' => ['content' => 'ok']]]]);
            });

            app(AiProviderService::class)->chat([
                ['role' => 'user', 'content' => 'Budi Santoso NIK 1234 5678 9012 3456 HP 0812-3456-7890 person@example.com alamat Jalan Merdeka 10'],
            ], [[
                'type' => 'function',
                'function' => ['name' => $toolName, 'arguments' => json_encode(['nomor_hp' => '0812-3456-7890', 'alamat_rumah' => 'Jalan Merdeka 10'])],
            ]]);
        }
    }

    public function test_br70_c06_provider_payload_filters_personal_data_and_keeps_name_by_default(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.primary.api_key' => 'test-key']);
        Http::fake(function ($request) {
            $payload = $request->data();
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('1234567890123456', $encoded);
            $this->assertStringNotContainsString('081234567890', $encoded);
            $this->assertStringNotContainsString('person@example.com', $encoded);
            $this->assertStringNotContainsString('Jalan Merdeka 10', $encoded);
            $this->assertStringContainsString('Budi Santoso', $encoded);

            return Http::response(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'Budi Santoso, NIK 1234567890123456, HP 081234567890, email person@example.com, alamat Jalan Merdeka 10',
        ])->assertOk();
    }

    public function test_br70_names_are_removed_when_setting_disabled(): void
    {
        [$branch, $user] = $this->branchAndUser();
        AppSetting::query()->create(['key' => 'ai.send_names', 'value' => false, 'group' => 'ai']);
        config(['ai.primary.api_key' => 'test-key']);
        Http::fake(function ($request) {
            $this->assertStringNotContainsString('Budi Santoso', json_encode($request->data(), JSON_UNESCAPED_UNICODE));

            return Http::response(['choices' => [['message' => ['content' => 'ok']]]]);
        });

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'Budi Santoso perlu tindak lanjut.',
        ])->assertOk();
    }

    public function test_branch_user_gets_read_only_local_answer_when_provider_is_unavailable(): void
    {
        [$branch, $user] = $this->branchAndUser();
        ContentItem::create([
            'branch_id' => $branch->id,
            'item_type' => 'content',
            'visibility' => 'team',
            'title' => 'Reels Akad Jepara',
            'scheduled_date' => today(),
            'deadline_date' => today(),
            'status' => 'idea',
            'created_by' => $user->id,
        ]);

        Http::fake(fn () => Http::response(['error' => 'down'], 500));

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jadwal konten hari ini apa saja?',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('provider', 'local')
            ->assertJsonFragment(['content' => 'Ada 1 jadwal content pada periode '.today()->toDateString().' sampai '.today()->toDateString().' untuk Jepara. '.today()->toDateString().': Reels Akad Jepara.']);

        $this->assertDatabaseHas('ai_chat_conversations', [
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'provider' => 'local',
        ]);
    }

    public function test_missing_primary_api_key_does_not_trigger_http_call_or_500(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config([
            'ai.primary.provider' => 'openrouter',
            'ai.primary.api_key' => null,
            'ai.fallback.provider' => 'nvidia',
            'ai.fallback.api_key' => null,
        ]);
        ContentItem::create([
            'branch_id' => $branch->id,
            'item_type' => 'content',
            'visibility' => 'team',
            'title' => 'Konten Tanpa Provider',
            'scheduled_date' => today(),
            'deadline_date' => today(),
            'status' => 'idea',
            'created_by' => $user->id,
        ]);

        Http::fake(fn () => Http::response(['should_not' => 'be called'], 500));

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jadwal konten hari ini apa saja?',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('provider', 'local')
            ->assertJsonFragment(['role' => 'assistant']);

        Http::assertNothingSent();
    }

    public function test_ai_tool_call_is_executed_with_branch_scope(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.primary.api_key' => 'test-key']);
        $otherBranch = Branch::create(['name' => 'Pati', 'code' => 'PTI', 'is_active' => true]);
        $this->pipelineCustomer($branch, 'A-01', 'Budi', 'akad');
        $this->pipelineCustomer($otherBranch, 'B-01', 'Sari', 'akad');

        Http::fakeSequence()
            ->push([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => 'count_by_stage', 'arguments' => json_encode(['stage' => 'akad'])],
                        ]],
                    ],
                ]],
            ])
            ->push([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => 'Ada 1 data akad untuk Jepara.'],
                ]],
            ]);

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jumlah akad ada berapa?',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('provider', 'local')
            ->assertSeeText('Ada 1 data Akad untuk Jepara.');

        $conversation = AiChatConversation::firstOrFail();
        $this->assertStringContainsString('Ada 1 data Akad untuk Jepara.', $conversation->messages[1]['content']);
    }

    public function test_bast_question_resolves_branch_name_without_hallucinating(): void
    {
        [, $user] = $this->superadminUser();
        $solo = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $malang = Branch::create(['name' => 'Malang', 'code' => 'MLG', 'is_active' => true]);
        $this->pipelineCustomer($solo, 'S-01', 'Budi', 'bast');
        $this->pipelineCustomer($malang, 'M-01', 'Sari', 'bast');
        $this->assertTrue($user->canViewAllBranches());
        $this->assertTrue(app(WorkspaceAccessService::class)->canViewBranch($user, $solo));

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'berapa bast untuk cabang solo?',
        ]);

        $response
            ->assertOk()
            ->assertSeeText('Ada 1 data BAST untuk Solo.');
    }

    public function test_follow_up_pipeline_question_reuses_branch_and_stage_context(): void
    {
        [, $user] = $this->superadminUser();
        $solo = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $malang = Branch::create(['name' => 'Malang', 'code' => 'MLG', 'is_active' => true]);

        foreach (range(1, 7) as $number) {
            $this->pipelineCustomer($solo, 'S-'.$number, 'Solo '.$number, 'bast');
        }

        foreach (range(1, 3) as $number) {
            $this->pipelineCustomer($malang, 'M-'.$number, 'Malang '.$number, 'bast');
        }

        $first = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'Jumlah bast untuk cabang solo ada berapa?',
        ]);

        $first
            ->assertOk()
            ->assertSeeText('Ada 7 data BAST untuk Solo.');

        $conversationId = $first->json('conversation_id');

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'conversation_id' => $conversationId,
            'message' => 'jumlah konsumennya ada berapa?',
        ])->assertOk()->assertSeeText('Ada 7 data BAST untuk Solo.');

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'conversation_id' => $conversationId,
            'message' => 'bukan semua cabang tapi untuk cabang solo saja',
        ])->assertOk()->assertSeeText('Ada 7 data BAST untuk Solo.');
    }

    public function test_superadmin_pipeline_follow_up_without_context_asks_for_branch(): void
    {
        [, $user] = $this->superadminUser();

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jumlah konsumennya ada berapa?',
        ])->assertOk()->assertSeeText('Untuk superadmin atau pusat, sebutkan cabang dulu');
    }

    public function test_local_parser_handles_known_pipeline_question_when_provider_is_unavailable(): void
    {
        [, $user] = $this->superadminUser();
        Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        config(['ai.enabled' => false]);
        Http::fake(fn () => Http::response(['should_not' => 'be used'], 500));

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'Jumlah bast untuk cabang solo ada berapa?',
        ])->assertOk()->assertSeeText('Ada 0 data BAST untuk Solo.');

        Http::assertNothingSent();
    }

    public function test_pipeline_question_includes_sync_action_when_cache_is_stale(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.sync_stale_minutes' => 5]);
        KonsumenProgressSyncStatus::create([
            'branch_id' => $branch->id,
            'status' => 'success',
            'finished_at' => now()->subMinutes(10),
        ]);

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jumlah akad ada berapa?',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('message.actions.0.label', 'Sync Sekarang')
            ->assertJsonPath('message.actions.0.method', 'POST')
            ->assertJsonPath('message.actions.0.url', route('konsumen-progress.sync'))
            ->assertJsonPath('message.actions.0.payload.branch_id', $branch->id);
    }

    public function test_pipeline_question_does_not_include_sync_action_when_cache_is_fresh(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.sync_stale_minutes' => 5]);
        KonsumenProgressSyncStatus::create([
            'branch_id' => $branch->id,
            'status' => 'success',
            'finished_at' => now()->subMinute(),
        ]);

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jumlah akad ada berapa?',
        ])->assertOk()->assertJsonPath('message.actions', []);
    }

    public function test_search_customer_includes_database_sync_action_when_cache_is_stale(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.sync_stale_minutes' => 5]);
        DatabaseSheetSyncStatus::create([
            'branch_id' => $branch->id,
            'status' => 'success',
            'finished_at' => now()->subMinutes(20),
        ]);

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'cari customer budi',
        ]);

        $response
            ->assertOk()
            ->assertJsonFragment(['key' => 'database'])
            ->assertJsonFragment(['url' => route('database.sync')]);
    }

    public function test_exact_pemberkasan_magelang_query_is_deterministic_and_never_calls_provider(): void
    {
        [, $user] = $this->superadminUser();
        $magelang = Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        $this->pipelineCustomer($magelang, 'MGL-01', 'Konsumen Pemberkasan', 'pemberkasan');
        KonsumenProgressSyncStatus::create(['branch_id' => $magelang->id, 'status' => 'success', 'finished_at' => now()]);
        config(['ai.routing_mode' => 'hybrid', 'ai.synthesize_tool_results' => false]);
        Http::fake(fn () => Http::response(['unexpected' => true], 500));

        $first = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'Berapa konsumen pemberkasan cabang Magelang?',
        ]);
        $first->assertOk()
            ->assertSeeText('Ada 1 data Pemberkasan untuk Magelang.')
            ->assertDontSeeText('Semua stage');

        $conversation = AiChatConversation::findOrFail($first->json('conversation_id'));
        $this->assertSame('pemberkasan', $conversation->messages[1]['tool_results'][0]['arguments']['stage']);
        $this->assertSame($magelang->id, $conversation->messages[1]['tool_results'][0]['arguments']['branch_id']);

        $second = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'conversation_id' => $conversation->id,
            'message' => 'Berapa konsumen pemberkasan cabang Magelang?',
        ]);
        $second->assertOk()->assertSeeText('Ada 1 data Pemberkasan untuk Magelang.');
        $conversation->refresh();
        $this->assertSame('pemberkasan', $conversation->messages[3]['tool_results'][0]['arguments']['stage']);
        Http::assertNothingSent();
    }

    public function test_explicit_stage_overrides_previous_all_or_invalid_stage_context(): void
    {
        [, $user] = $this->superadminUser();
        $magelang = Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        $this->pipelineCustomer($magelang, 'MGL-02', 'Konsumen Context', 'pemberkasan');
        config(['ai.routing_mode' => 'hybrid', 'ai.synthesize_tool_results' => false]);

        foreach (['semua stage', 'pemberkasan cabang Magelang'] as $storedStage) {
            $conversation = AiChatConversation::create([
                'user_id' => $user->id,
                'title' => 'Context test',
                'messages' => [[
                    'role' => 'assistant',
                    'content' => 'context lama',
                    'tool_results' => [[
                        'name' => 'count_by_stage',
                        'arguments' => ['stage' => $storedStage, 'branch_id' => $magelang->id],
                        'result' => ['stage' => $storedStage, 'branch_id' => $magelang->id],
                    ]],
                ]],
            ]);

            $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
                'conversation_id' => $conversation->id,
                'message' => 'Berapa konsumen pemberkasan cabang Magelang?',
            ]);
            $response->assertOk()->assertSeeText('Ada 1 data Pemberkasan untuk Magelang.');
            $conversation->refresh();
            $this->assertSame('pemberkasan', collect($conversation->messages)->last()['tool_results'][0]['arguments']['stage']);
        }
    }

    public function test_supported_pipeline_aliases_and_all_stage_query_route_canonically(): void
    {
        [, $user] = $this->superadminUser();
        $branches = [
            'Solo' => Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]),
            'Jepara' => Branch::create(['name' => 'Jepara', 'code' => 'JPR', 'is_active' => true]),
            'Magelang' => Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]),
            'Malang' => Branch::create(['name' => 'Malang', 'code' => 'MLG', 'is_active' => true]),
        ];
        $cases = [
            ['jumlah akad cabang Solo', 'Solo', 'akad'],
            ['berapa proses bank cabang Jepara', 'Jepara', 'proses_bank'],
            ['berapa PPJB Dev cabang Magelang', 'Magelang', 'ppjb_dev'],
            ['berapa BI Checking cabang Malang', 'Malang', 'bi_checking'],
        ];
        foreach ($cases as [$message, $branchName, $stage]) {
            $this->pipelineCustomer($branches[$branchName], $branchName.'-01', $branchName.' Customer', $stage);
            $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), ['message' => $message]);
            $response->assertOk();
            $conversation = AiChatConversation::findOrFail($response->json('conversation_id'));
            $this->assertSame($stage, $conversation->messages[1]['tool_results'][0]['arguments']['stage']);
        }

        $all = $this->actingAs($user)->postJson(route('ai-chat.chat'), ['message' => 'jumlah semua pipeline cabang Magelang']);
        $all->assertOk()->assertSeeText('Semua stage');
        $conversation = AiChatConversation::findOrFail($all->json('conversation_id'));
        $this->assertArrayNotHasKey('stage', $conversation->messages[1]['tool_results'][0]['arguments']);
    }

    public function test_provider_composite_stage_argument_is_rejected_without_counting_all_stages(): void
    {
        [, $user] = $this->superadminUser();
        $magelang = Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        config(['ai.routing_mode' => 'provider', 'ai.primary.api_key' => 'test-key']);
        Http::fakeSequence()
            ->push([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'invalid-stage',
                            'type' => 'function',
                            'function' => [
                                'name' => 'count_by_stage',
                                'arguments' => json_encode(['stage' => 'pemberkasan cabang Magelang', 'branch_id' => $magelang->id]),
                            ],
                        ]],
                    ],
                ]],
            ])
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Stage tidak dikenali.']]]]);

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), ['message' => 'cek pipeline Magelang']);
        $response->assertOk();
        $conversation = AiChatConversation::findOrFail($response->json('conversation_id'));
        $result = $conversation->messages[1]['tool_results'][0]['result'];
        $this->assertSame('pemberkasan cabang Magelang', $result['received_stage']);
        $this->assertStringContainsString('tidak dikenali', $result['error']);
        $this->assertArrayNotHasKey('count', $result);
    }

    public function test_count_by_stage_schema_and_capabilities_only_advertise_supported_stages(): void
    {
        $definition = collect(app(AiToolRegistry::class)->definitions())
            ->first(fn ($tool) => $tool['function']['name'] === 'count_by_stage');
        $this->assertSame(['bi_checking', 'PSJB', 'pemberkasan', 'proses_bank', 'ppjb_dev', 'akad', 'bast'], $definition['function']['parameters']['properties']['stage']['enum']);
        $this->assertStringNotContainsString('booking', strtolower($definition['function']['description']));
        $this->assertStringNotContainsString('sp3k', strtolower($definition['function']['description']));

        [, $user] = $this->superadminUser();
        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), ['message' => 'data apa yang bisa kamu cari?']);
        $response->assertOk()->assertDontSeeText('Booking')->assertDontSeeText('SP3K')->assertDontSeeText('Wawancara');
    }

    public function test_stale_magelang_result_returns_explicit_sync_action_contract(): void
    {
        [, $user] = $this->superadminUser();
        $magelang = Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        KonsumenProgressSyncStatus::create(['branch_id' => $magelang->id, 'status' => 'success', 'finished_at' => now()->subMinutes(10)]);

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'Berapa konsumen pemberkasan cabang Magelang?',
        ]);
        $response->assertOk()
            ->assertJsonPath('message.actions.0.key', 'konsumen_progress')
            ->assertJsonPath('message.actions.0.method', 'POST')
            ->assertJsonPath('message.actions.0.url', route('konsumen-progress.sync'))
            ->assertJsonPath('message.actions.0.payload.branch_id', $magelang->id);
    }

    public function test_running_sync_does_not_return_another_sync_action(): void
    {
        [$branch, $user] = $this->branchAndUser();
        KonsumenProgressSyncStatus::create(['branch_id' => $branch->id, 'status' => 'running', 'started_at' => now()]);

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jumlah akad ada berapa?',
        ])->assertOk()->assertJsonPath('message.actions', []);
    }

    public function test_branch_user_sync_json_rejects_manipulated_branch(): void
    {
        [$branch, $user] = $this->branchAndUser();
        $other = Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        $sync = Mockery::mock(KonsumenProgressSyncService::class);
        $sync->shouldNotReceive('syncBranch');
        $this->app->instance(KonsumenProgressSyncService::class, $sync);

        $this->actingAs($user)->postJson(route('konsumen-progress.sync'), ['branch_id' => $other->id])
            ->assertForbidden();
    }

    public function test_failed_sync_json_returns_useful_error(): void
    {
        [$branch, $user] = $this->branchAndUser();
        $sync = Mockery::mock(KonsumenProgressSyncService::class);
        $sync->shouldReceive('syncBranch')->once()
            ->with(Mockery::on(fn (Branch $selected) => $selected->is($branch)), $user->id)
            ->andReturn(['ok' => false, 'message' => 'Google API unavailable', 'summary' => []]);
        $this->app->instance(KonsumenProgressSyncService::class, $sync);

        $this->actingAs($user)->postJson(route('konsumen-progress.sync'), ['branch_id' => $branch->id])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'Sinkronisasi gagal sebelum seluruh data dapat diperbarui.')
            ->assertJsonPath('error_code', 'google_connection_failed');
    }

    public function test_ai_widget_is_hidden_from_layout(): void
    {
        [, $user] = $this->branchAndUser();

        $this->actingAs($user)->get(route('content-calendar.index'))
            ->assertOk()
            ->assertSee('name="csrf-token"', false)
            ->assertDontSee('x-ref="chatInput"', false)
            ->assertDontSee('Menyinkronkan...', false)
            ->assertDontSee('action.success_message', false);
    }

    public function test_pipeline_count_uses_current_stage_projection_and_deduplicates_id_kavling(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.enabled' => false]);
        $this->pipelineCustomer($branch, 'A-01', 'Budi', 'akad');
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'bast',
            'row_hash' => 'bast-'.$branch->id.'-A-01',
            'row_data' => ['id_kavling' => 'A-01'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'bast',
            'row_hash' => 'bast-duplicate-'.$branch->id.'-A-01',
            'row_data' => ['id_kavling' => 'A-01'],
        ]);

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jumlah akad ada berapa?',
        ])->assertOk()->assertSeeText('Ada 0 data Akad untuk Jepara.');

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jumlah bast ada berapa?',
        ])->assertOk()->assertSeeText('Ada 1 data BAST untuk Jepara.');
    }

    public function test_pipeline_date_filter_only_uses_explicit_stage_date_fields(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.enabled' => false]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'data_konsumen',
            'row_hash' => 'konsumen-date-test',
            'row_data' => ['id_kavling' => 'A-99', 'nama_konsumen' => 'Tanggal Palsu'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'akad',
            'row_hash' => 'akad-date-test',
            'row_data' => ['id_kavling' => 'A-99', 'nomor_urut' => today()->toDateString(), 'progress' => '2026'],
        ]);

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'jumlah akad hari ini ada berapa?',
        ])->assertOk()->assertSeeText('Ada 0 data Akad untuk Jepara.');
    }

    public function test_customer_search_finds_database_record_after_300_and_does_not_store_sensitive_fields(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.enabled' => false]);
        foreach (range(1, 305) as $number) {
            DatabaseSheetRecord::create([
                'branch_id' => $branch->id,
                'sheet_id' => 'sheet-'.$branch->id,
                'sheet_name' => 'Leads',
                'row_number' => $number,
                'oasis_sync_id' => 'row-'.$number,
                'headers' => ['nama_konsumen'],
                'row_data' => ['nama_konsumen' => 'Customer '.$number],
                'sync_status' => 'synced',
                'last_synced_at' => now(),
            ]);
        }
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'Leads',
            'row_number' => 306,
            'oasis_sync_id' => 'target-row',
            'headers' => ['nama_konsumen', 'NIK', 'alamat'],
            'row_data' => ['nama_konsumen' => 'Indra Maulana Adi Yudanto', 'NIK' => '3374123456789999', 'alamat' => 'Alamat Rahasia'],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'cari konsumen bernama Indra Maulana Adi Yudanto',
        ])->assertOk()->assertSeeText('Ditemukan 1 hasil');

        $conversationJson = json_encode(AiChatConversation::firstOrFail()->messages);
        $this->assertStringContainsString('Indra Maulana Adi Yudanto', $conversationJson);
        $this->assertStringNotContainsString('3374123456789999', $conversationJson);
        $this->assertStringNotContainsString('Alamat Rahasia', $conversationJson);
    }

    public function test_br70_real_tool_results_are_filtered_while_protocol_fields_and_branch_names_remain(): void
    {
        [$branch, $user] = $this->branchAndUser();
        AppSetting::query()->create(['key' => 'ai.send_names', 'value' => false, 'group' => 'ai']);
        config(['ai.routing_mode' => 'provider', 'ai.primary.api_key' => 'test-key']);
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'Leads',
            'row_number' => 2,
            'oasis_sync_id' => 'real-tool-target',
            'headers' => ['nama_konsumen', 'nik', 'no_hp', 'email', 'alamat'],
            'row_data' => [
                'nama_konsumen' => 'Budi Konsumen',
                'nik' => '1234 5678 9012 3456',
                'no_hp' => '0812-3456-7890',
                'email' => 'person@example.com',
                'alamat' => 'Jalan Merdeka 10',
            ],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);

        $requests = [];
        Http::fake(function ($request) use (&$requests, $branch) {
            $requests[] = $request->data();
            if (count($requests) === 1) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        ['id' => 'call-search', 'type' => 'function', 'function' => ['name' => 'search_customer', 'arguments' => json_encode(['query' => 'Budi'])]],
                        ['id' => 'call-branch', 'type' => 'function', 'function' => ['name' => 'get_branch_info', 'arguments' => json_encode(['branch_id' => $branch->id])]],
                    ],
                ]]]]);
            }

            return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Data sudah disaring.']]]]);
        });

        $this->actingAs($user)->postJson(route('ai-chat.chat'), ['message' => 'Cari Budi dan info cabang.'])->assertOk();

        $this->assertCount(2, $requests);
        $secondPayload = json_encode($requests[1], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('1234 5678 9012 3456', $secondPayload);
        $this->assertStringNotContainsString('0812-3456-7890', $secondPayload);
        $this->assertStringNotContainsString('person@example.com', $secondPayload);
        $this->assertStringNotContainsString('Jalan Merdeka 10', $secondPayload);
        $this->assertStringNotContainsString('Budi Konsumen', $secondPayload);
        $this->assertStringContainsString('search_customer', $secondPayload);
        $this->assertStringContainsString('get_branch_info', $secondPayload);
        $this->assertStringContainsString($branch->name, $secondPayload);
    }

    public function test_provider_tool_calls_are_allowlisted_limited_deduplicated_and_sanitized(): void
    {
        [$branch, $user] = $this->branchAndUser();
        config(['ai.routing_mode' => 'provider', 'ai.primary.api_key' => 'test-key', 'ai.max_tool_calls' => 3]);
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'Leads',
            'row_number' => 1,
            'oasis_sync_id' => 'provider-target',
            'headers' => ['nama_konsumen', 'NPWP'],
            'row_data' => ['nama_konsumen' => 'Budi Provider', 'NPWP' => '99.999.999.9-999.999'],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);
        Http::fakeSequence()
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                ['id' => '1', 'type' => 'function', 'function' => ['name' => 'dangerous_sql', 'arguments' => '{}']],
                ['id' => '2', 'type' => 'function', 'function' => ['name' => 'search_customer', 'arguments' => json_encode(['query' => 'Budi Provider', 'branch_id' => $branch->id])]],
                ['id' => '3', 'type' => 'function', 'function' => ['name' => 'search_customer', 'arguments' => json_encode(['query' => 'Budi Provider', 'branch_id' => $branch->id])]],
                ['id' => '4', 'type' => 'function', 'function' => ['name' => 'get_branch_info', 'arguments' => '{}']],
            ]]]]])
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Ditemukan Budi Provider.']]]]);

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'tolong bantu cari data budi provider',
        ])->assertOk()->assertSeeText('Ditemukan Budi Provider.');

        $messages = AiChatConversation::firstOrFail()->messages;
        $toolResults = $messages[1]['tool_results'];
        $this->assertCount(1, $toolResults);
        $this->assertSame('search_customer', $toolResults[0]['name']);
        $this->assertStringNotContainsString('99.999.999.9-999.999', json_encode($messages));
    }

    public function test_dana_talangan_answer_includes_grounded_record_detail(): void
    {
        [, $user] = $this->superadminUser();
        $malang = Branch::create(['name' => 'Malang', 'code' => 'MLG', 'is_active' => true]);
        DanaTalangan::create([
            'branch_id' => $malang->id,
            'created_by' => $user->id,
            'tanggal' => today(),
            'nama_konsumen' => 'Andre Sutikna',
            'kav' => 'A-12',
            'project_name' => 'Oasis Malang',
            'status' => 'lunas',
            'konfirmasi_keuangan' => true,
        ]);

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'berapa jumlah dana talangan malang?',
        ]);

        $response
            ->assertOk()
            ->assertSeeText('Ada 1 data Dana Talangan untuk Malang.')
            ->assertSeeText('Andre Sutikna - status lunas - kav A-12 - Oasis Malang');
    }

    public function test_capabilities_and_unknown_questions_are_safe(): void
    {
        [, $user] = $this->superadminUser();

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'data apa yang bisa kamu cari?',
        ])->assertOk()->assertSeeText('Saya bisa membaca data berikut:')->assertSeeText('Dana Talangan');

        config(['ai.enabled' => false]);
        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'di dashboard cabang mana yang perlu dicek?',
        ])->assertOk()->assertSeeText('Saya belum mengenali pertanyaan itu.');
    }

    public function test_unknown_question_uses_configured_provider(): void
    {
        [, $user] = $this->superadminUser();
        config([
            'ai.primary.provider' => 'openrouter',
            'ai.primary.api_key' => 'test-key',
            'ai.primary.model' => 'test-model',
            'ai.fallback.provider' => 'nvidia',
            'ai.fallback.api_key' => null,
        ]);
        Http::fake(fn () => Http::response([
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Jawaban dari provider.'],
            ]],
        ]));

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'tolong jelaskan cara membaca dashboard ini',
        ])->assertOk()
            ->assertJsonPath('provider', 'openrouter')
            ->assertJsonPath('model', 'test-model')
            ->assertJsonPath('message.content', 'Jawaban dari provider.');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/chat/completions'));
    }

    public function test_user_cannot_open_other_users_conversation(): void
    {
        [$branch, $owner] = $this->branchAndUser();
        [, $otherUser] = $this->branchAndUser('Pati', 'PTI');
        $conversation = AiChatConversation::create([
            'user_id' => $owner->id,
            'branch_id' => $branch->id,
            'title' => 'Rahasia',
            'messages' => [],
        ]);

        $this->actingAs($otherUser)->getJson(route('ai-chat.show', $conversation))->assertNotFound();
        $this->actingAs($otherUser)->deleteJson(route('ai-chat.destroy', $conversation))->assertNotFound();
    }

    public function test_user_can_delete_own_conversation_and_it_disappears_from_index(): void
    {
        [$branch, $user] = $this->branchAndUser();
        $conversation = AiChatConversation::create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'title' => 'Percakapan untuk dihapus',
            'messages' => [],
        ]);

        $this->actingAs($user)->deleteJson(route('ai-chat.destroy', $conversation))
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertDatabaseMissing('ai_chat_conversations', ['id' => $conversation->id]);
        $this->actingAs($user)->getJson(route('ai-chat.index'))
            ->assertOk()
            ->assertJsonMissing(['id' => $conversation->id]);
    }

    public function test_chat_response_assistant_timestamp_matches_persisted_timestamp(): void
    {
        [, $user] = $this->branchAndUser();
        config(['ai.enabled' => false]);

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'data apa yang bisa kamu cari?',
        ])->assertOk()->assertJsonStructure(['message' => ['role', 'content', 'actions', 'at']]);

        $conversation = AiChatConversation::findOrFail($response->json('conversation_id'));
        $this->assertSame($conversation->messages[1]['at'], $response->json('message.at'));
    }

    public function test_historical_messages_without_timestamp_remain_readable(): void
    {
        [$branch, $user] = $this->branchAndUser();
        $conversation = AiChatConversation::create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'title' => 'Riwayat lama',
            'messages' => [['role' => 'assistant', 'content' => 'Pesan tanpa timestamp']],
        ]);

        $this->actingAs($user)->getJson(route('ai-chat.show', $conversation))
            ->assertOk()
            ->assertJsonPath('conversation.messages.0.content', 'Pesan tanpa timestamp')
            ->assertJsonMissingPath('conversation.messages.0.at');
    }

    public function test_customer_search_follow_up_reuses_query_and_changes_only_branch(): void
    {
        [, $user] = $this->superadminUser();
        $solo = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $magelang = Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        config(['ai.routing_mode' => 'hybrid', 'ai.synthesize_tool_results' => false]);
        Http::fake(fn () => Http::response(['unexpected' => true], 500));

        $first = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'cari konsumen atas nama Indra Maulana di Solo',
        ])->assertOk();
        $conversationId = $first->json('conversation_id');

        $second = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'conversation_id' => $conversationId,
            'message' => 'coba cari di magelang',
        ])->assertOk()
            ->assertSeeText('Indra Maulana')
            ->assertDontSeeText('atas nama di magelang');

        $conversation = AiChatConversation::findOrFail($conversationId);
        $tool = collect($conversation->messages)->last()['tool_results'][0];
        $this->assertSame('search_customer', $tool['name']);
        $this->assertSame('Indra Maulana', $tool['arguments']['query']);
        $this->assertSame($magelang->id, $tool['arguments']['branch_id']);
        $this->assertNotSame($solo->id, $tool['arguments']['branch_id']);
        Http::assertNothingSent();
    }

    public function test_zero_result_context_survives_repeated_branch_refinements_and_reload(): void
    {
        [, $user] = $this->superadminUser();
        foreach ([['Solo', 'SLO'], ['Magelang', 'MGL'], ['Jepara', 'JPR']] as [$name, $code]) {
            Branch::create(['name' => $name, 'code' => $code, 'is_active' => true]);
        }
        config(['ai.routing_mode' => 'hybrid', 'ai.synthesize_tool_results' => false]);

        $first = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'message' => 'cari konsumen Indra Maulana di Solo',
        ])->assertOk()->assertSeeText('Tidak ditemukan konsumen atas nama Indra Maulana');
        $conversationId = $first->json('conversation_id');

        $this->actingAs($user)->getJson(route('ai-chat.show', $conversationId))->assertOk();
        foreach (['coba cari di Magelang', 'kalau Jepara?', 'sekarang Solo'] as $message) {
            $this->actingAs($user)->postJson(route('ai-chat.chat'), [
                'conversation_id' => $conversationId,
                'message' => $message,
            ])->assertOk()->assertSeeText('Indra Maulana')->assertDontSeeText('atas nama di ');
        }

        $conversation = AiChatConversation::findOrFail($conversationId);
        foreach (collect($conversation->messages)->where('role', 'assistant')->skip(1) as $message) {
            $this->assertSame('Indra Maulana', $message['tool_results'][0]['arguments']['query']);
        }
    }

    public function test_new_explicit_customer_query_replaces_context_and_strips_branch_clause(): void
    {
        [, $user] = $this->superadminUser();
        $solo = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $magelang = Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        $first = $this->actingAs($user)->postJson(route('ai-chat.chat'), ['message' => 'cari konsumen Indra Maulana di Solo']);

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'conversation_id' => $first->json('conversation_id'),
            'message' => 'cari konsumen Budi Santoso di Magelang',
        ])->assertOk();

        $conversation = AiChatConversation::findOrFail($first->json('conversation_id'));
        $tool = collect($conversation->messages)->last()['tool_results'][0];
        $this->assertSame('Budi Santoso', $tool['arguments']['query']);
        $this->assertSame($magelang->id, $tool['arguments']['branch_id']);
        $this->assertNotSame($solo->id, $tool['arguments']['branch_id']);
    }

    public function test_customer_query_extractor_distinguishes_name_from_branch_refinement(): void
    {
        Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        $tools = app(AiToolRegistry::class);

        $this->assertNull($tools->extractCustomerSearchQuery('coba cari di Magelang'));
        $this->assertNull($tools->extractCustomerSearchQuery('cari cabang Magelang'));
        $this->assertSame('Indra Maulana', $tools->extractCustomerSearchQuery('cari konsumen Indra Maulana di Magelang'));
        $this->assertSame('Budi', $tools->extractCustomerSearchQuery('cari konsumen Budi'));
    }

    public function test_branch_user_cannot_refine_customer_search_to_other_branch(): void
    {
        [$solo, $user] = $this->branchAndUser('Solo', 'SLO');
        Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        $first = $this->actingAs($user)->postJson(route('ai-chat.chat'), ['message' => 'cari konsumen Indra Maulana']);

        $response = $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'conversation_id' => $first->json('conversation_id'),
            'message' => 'coba cari di Magelang',
        ])->assertOk()->assertSeeText('Anda tidak memiliki akses ke cabang Magelang.');

        $conversation = AiChatConversation::findOrFail($first->json('conversation_id'));
        $tool = collect($conversation->messages)->last()['tool_results'][0];
        $this->assertSame('ask_clarification', $tool['name']);
        $this->assertSame($solo->id, $conversation->branch_id);
        $this->assertArrayNotHasKey('branch_id', $tool['arguments']);
    }

    public function test_sync_success_does_not_remove_customer_search_context(): void
    {
        [, $user] = $this->superadminUser();
        $solo = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $magelang = Branch::create(['name' => 'Magelang', 'code' => 'MGL', 'is_active' => true]);
        $first = $this->actingAs($user)->postJson(route('ai-chat.chat'), ['message' => 'cari konsumen Indra Maulana di Solo']);
        $sync = Mockery::mock(KonsumenProgressSyncService::class);
        $sync->shouldReceive('syncBranch')->once()->andReturn(['ok' => true, 'message' => 'OK', 'summary' => ['data_konsumen' => 0]]);
        $this->app->instance(KonsumenProgressSyncService::class, $sync);
        $this->actingAs($user)->postJson(route('konsumen-progress.sync'), ['branch_id' => $solo->id])->assertOk();

        $this->actingAs($user)->postJson(route('ai-chat.chat'), [
            'conversation_id' => $first->json('conversation_id'),
            'message' => 'coba cari di Magelang',
        ])->assertOk();

        $conversation = AiChatConversation::findOrFail($first->json('conversation_id'));
        $tool = collect($conversation->messages)->last()['tool_results'][0];
        $this->assertSame('Indra Maulana', $tool['arguments']['query']);
        $this->assertSame($magelang->id, $tool['arguments']['branch_id']);
    }

    public function test_ai_widget_is_not_rendered_in_layout(): void
    {
        [, $user] = $this->branchAndUser();

        $response = $this->actingAs($user)->get(route('content-calendar.index'));
        $response
            ->assertOk()
            ->assertDontSee('x-ref="chatInput"', false)
            ->assertDontSee('focusInput()', false)
            ->assertDontSee('@keydown.enter="if (!$event.shiftKey) { $event.preventDefault(); send(); }"', false)
            ->assertDontSee('@click.stop="deleteConversation(conversation, $event)"', false)
            ->assertDontSee("method: 'DELETE'", false)
            ->assertDontSee('formatMessageTime(value)', false);
        $this->assertDoesNotMatchRegularExpression('/this\.loading = false;\s*this\.scrollDown\(\);\s*this\.focusInput\(\);/', $response->getContent());
    }

    public function test_cross_module_search_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Pencarian Data Mengikuti Cakupan Akses';
        $migration = require database_path('migrations/2026_09_10_000005_fix_cross_module_search_scope_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        [, $actor] = $this->superadminUser();
        $this->actingAs($actor)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    public function test_count_by_stage_requires_consumer_progress_view_permission(): void
    {
        [$branch, $user] = $this->branchAndUserWithoutModulePermissions('Jepara', 'JPR', 'consumer_progress_view_locked');

        $result = app(AiToolRegistry::class)->execute('count_by_stage', ['stage' => 'akad'], $user);

        $this->assertSame('Anda tidak memiliki izin melihat data Konsumen Progress.', $result['error']);
        $this->assertSame('Konsumen Progress', $result['source_module']);
        $this->assertArrayNotHasKey('count', $result);
    }

    public function test_dana_summary_requires_bridge_fund_view_permission(): void
    {
        [$branch, $user] = $this->branchAndUserWithoutModulePermissions('Solo', 'SLO', 'bridge_fund_view_locked');
        DanaTalangan::create([
            'branch_id' => $branch->id,
            'created_by' => $user->id,
            'tanggal' => today(),
            'nama_konsumen' => 'Locked Out',
            'kav' => 'A-01',
            'project_name' => 'Oasis Solo',
            'status' => 'sanggup',
        ]);

        $result = app(AiToolRegistry::class)->execute('get_dana_talangan_summary', [], $user);

        $this->assertSame('Anda tidak memiliki izin melihat data Dana Talangan.', $result['error']);
        $this->assertSame('Dana Talangan', $result['source_module']);
        $this->assertArrayNotHasKey('count', $result);
    }

    public function test_search_customer_hides_module_rows_without_coarse_view_permissions(): void
    {
        $branch = Branch::create(['name' => 'Jepara', 'code' => 'JPR', 'is_active' => true]);
        $project = $this->makeProject($branch, 'Oasis Jepara');
        $role = Role::create(['name' => 'Search Limited', 'slug' => 'search_limited', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'database.view_assigned', 'consumer_progress.view_assigned', 'bridge_fund.view_assigned',
        ])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        DB::table('project_user')->insert([
            'user_id' => $user->id, 'project_id' => $project->id, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'data_konsumen',
            'row_hash' => 'konsumen-limited-A-01',
            'row_data' => ['id_kavling' => 'A-01', 'nama_konsumen' => 'Sengir Budi', 'project_name' => 'Oasis Jepara'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'akad',
            'row_hash' => 'akad-limited-A-01',
            'row_data' => ['id_kavling' => 'A-01'],
        ]);
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'leads',
            'row_number' => 1,
            'oasis_sync_id' => 'row-search-limited',
            'headers' => ['nama_konsumen', 'project_name'],
            'row_data' => ['nama_konsumen' => 'Sengir Budi', 'project_name' => 'Oasis Jepara'],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);
        DanaTalangan::create([
            'branch_id' => $branch->id,
            'created_by' => $user->id,
            'tanggal' => today(),
            'nama_konsumen' => 'Sengir Budi',
            'kav' => 'A-03',
            'project_name' => 'Oasis Jepara',
            'status' => 'sanggup',
        ]);

        $result = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Sengir'], $user);

        $this->assertSame([], $result['results']);
    }

    public function test_search_customer_hides_same_branch_other_project_rows_for_assigned_scope(): void
    {
        $branch = Branch::create(['name' => 'Jepara', 'code' => 'JPR', 'is_active' => true]);
        $other = $this->makeProject($branch, 'Medokan');
        $assigned = $this->makeProject($branch, 'Oasis Medokan');
        $role = Role::create(['name' => 'Search Assigned', 'slug' => 'search_assigned', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'database.view', 'consumer_progress.view', 'bridge_fund.view',
            'database.view_assigned', 'consumer_progress.view_assigned', 'bridge_fund.view_assigned',
        ])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        DB::table('project_user')->insert([
            'user_id' => $user->id, 'project_id' => $assigned->id, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'data_konsumen',
            'row_hash' => 'row-konsumen-assigned',
            'row_data' => ['id_kavling' => 'A-01', 'nama_konsumen' => 'Sengir Assigned', 'project_name' => 'Oasis Medokan'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'akad',
            'row_hash' => 'row-akad-assigned',
            'row_data' => ['id_kavling' => 'A-01'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'data_konsumen',
            'row_hash' => 'row-konsumen-other',
            'row_data' => ['id_kavling' => 'B-01', 'nama_konsumen' => 'Sengir Other', 'project_name' => 'Medokan'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'bast',
            'row_hash' => 'row-bast-other',
            'row_data' => ['id_kavling' => 'B-01'],
        ]);
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'leads',
            'row_number' => 1,
            'oasis_sync_id' => 'row-db-other',
            'headers' => ['nama_konsumen', 'project_name'],
            'row_data' => ['nama_konsumen' => 'Sengir Database', 'project_name' => 'Medokan'],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);

        $result = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Sengir'], $user);

        $projects = collect($result['results'])->pluck('project_name')->unique()->all();
        $this->assertEquals(['Oasis Medokan'], $projects);
        $this->assertNotContains('Medokan', $projects);
    }

    public function test_dana_summary_and_search_hide_same_branch_other_project_rows_for_assigned_scope(): void
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $assigned = $this->makeProject($branch, 'Oasis Solo');
        $other = $this->makeProject($branch, 'Oasis Karanganyar');
        $role = Role::create(['name' => 'Dana Assigned', 'slug' => 'dana_assigned_search', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'bridge_fund.view', 'bridge_fund.view_assigned',
            'database.view', 'database.view_assigned',
            'consumer_progress.view', 'consumer_progress.view_assigned',
        ])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        DB::table('project_user')->insert([
            'user_id' => $user->id, 'project_id' => $assigned->id, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->makeDanaTalangan($branch, $user, 'Andre Sutikna', $assigned, 'Oasis Solo');
        $this->makeDanaTalangan($branch, $user, 'Other Project Row', $other, 'Oasis Karanganyar');
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'data_konsumen',
            'row_number' => 1,
            'oasis_sync_id' => 'row-assigned-db',
            'headers' => ['nama_konsumen', 'project_name'],
            'row_data' => ['nama_konsumen' => 'Andre Sutikna', 'project_name' => 'Oasis Karanganyar'],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);

        $summary = app(AiToolRegistry::class)->execute('get_dana_talangan_summary', ['query' => 'Andre'], $user);
        $this->assertSame(1, $summary['count']);
        $this->assertSame('Andre Sutikna', $summary['records'][0]['nama_konsumen']);

        $search = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Andre'], $user);
        $modules = collect($search['results'])->pluck('source_module')->all();
        $this->assertContains('Dana Talangan', $modules);
        $this->assertNotContains('Database', $modules);
        $this->assertNotContains('Oasis Karanganyar', collect($search['results'])->pluck('project_name')->all());
    }

    public function test_search_customer_requires_scoped_permission_besides_coarse_view(): void
    {
        $branch = Branch::create(['name' => 'Jepara', 'code' => 'JPR', 'is_active' => true]);
        $role = Role::create(['name' => 'Coarse Only', 'slug' => 'coarse_only_search', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'database.view', 'consumer_progress.view', 'bridge_fund.view',
        ])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'leads',
            'row_number' => 1,
            'oasis_sync_id' => 'row-coarse-only',
            'headers' => ['nama_konsumen', 'project_name'],
            'row_data' => ['nama_konsumen' => 'Sengir Coarse', 'project_name' => 'Oasis Jepara'],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);

        $result = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Sengir'], $user);

        $this->assertSame([], $result['results']);
    }

    public function test_search_customer_resolves_project_labels_inside_row_branch(): void
    {
        $branchA = Branch::create(['name' => 'Cabang A', 'code' => 'CBA', 'is_active' => true]);
        $branchB = Branch::create(['name' => 'Cabang B', 'code' => 'CBB', 'is_active' => true]);
        $projectA = $this->makeProject($branchA, 'Proyek Sama');
        $this->makeProject($branchB, 'Proyek Sama');
        $role = Role::create(['name' => 'Assigned Cross Branch', 'slug' => 'assigned_cross_branch', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'database.view', 'database.view_assigned', 'consumer_progress.view', 'consumer_progress.view_assigned',
        ])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branchA->id, 'password_changed_at' => now()]);
        $user->branches()->attach($branchB->id);
        DB::table('project_user')->insert([
            'user_id' => $user->id, 'project_id' => $projectA->id, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branchA->id,
            'sheet_id' => 'sheet-'.$branchA->id,
            'sheet_name' => 'data_konsumen',
            'row_hash' => 'row-konsumen-a',
            'row_data' => ['id_kavling' => 'A-01', 'nama_konsumen' => 'Sengir Cabang', 'project_name' => 'Proyek Sama'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branchA->id,
            'sheet_id' => 'sheet-'.$branchA->id,
            'sheet_name' => 'akad',
            'row_hash' => 'row-akad-a',
            'row_data' => ['id_kavling' => 'A-01'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branchB->id,
            'sheet_id' => 'sheet-'.$branchB->id,
            'sheet_name' => 'data_konsumen',
            'row_hash' => 'row-konsumen-b',
            'row_data' => ['id_kavling' => 'B-01', 'nama_konsumen' => 'Sengir Cabang', 'project_name' => 'Proyek Sama'],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branchB->id,
            'sheet_id' => 'sheet-'.$branchB->id,
            'sheet_name' => 'bast',
            'row_hash' => 'row-bast-b',
            'row_data' => ['id_kavling' => 'B-01'],
        ]);
        DatabaseSheetRecord::create([
            'branch_id' => $branchB->id,
            'sheet_id' => 'sheet-'.$branchB->id,
            'sheet_name' => 'leads',
            'row_number' => 1,
            'oasis_sync_id' => 'row-db-cross-branch',
            'headers' => ['nama_konsumen', 'project_name'],
            'row_data' => ['nama_konsumen' => 'Sengir Cabang', 'project_name' => 'Proyek Sama'],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);

        $result = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Sengir'], $user);

        $branches = collect($result['results'])->pluck('branch')->unique()->values()->all();
        $this->assertSame(['Cabang A'], $branches);
        $this->assertNotContains('Cabang B', $branches);
    }

    public function test_database_and_pipeline_tools_respect_branch_scope_contract(): void
    {
        [$branch, $user] = $this->branchAndUser();
        $other = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $this->pipelineCustomer($branch, 'A-01', 'Budi Jepara', 'akad');
        $this->pipelineCustomer($other, 'B-01', 'Budi Solo', 'akad');
        DatabaseSheetRecord::create([
            'branch_id' => $other->id,
            'sheet_id' => 'sheet-'.$other->id,
            'sheet_name' => 'leads',
            'row_number' => 1,
            'oasis_sync_id' => 'row-other-branch',
            'headers' => ['nama_konsumen', 'project_name'],
            'row_data' => ['nama_konsumen' => 'Budi Other Branch', 'project_name' => 'Oasis Solo'],
            'sync_status' => 'synced',
            'last_synced_at' => now(),
        ]);

        $result = app(AiToolRegistry::class)->execute('count_by_stage', ['stage' => 'akad'], $user);
        $this->assertSame(1, $result['count']);
        $this->assertSame($branch->id, $result['branch_id']);

        $search = app(AiToolRegistry::class)->execute('search_customer', ['query' => 'Budi'], $user);
        $branches = collect($search['results'])->pluck('branch')->unique()->all();
        $this->assertSame(['Jepara'], $branches);
    }

    public function test_today_summary_requires_module_view_permission(): void
    {
        [$branch, $user] = $this->branchAndUserWithoutModulePermissions('Jepara', 'JPR', 'planner_locked');

        $result = app(AiToolRegistry::class)->execute('get_today_summary', [], $user);

        $this->assertSame('Anda tidak memiliki izin melihat data ringkasan hari ini.', $result['error']);
    }

    public function test_today_summary_does_not_read_modules_without_their_view_permission(): void
    {
        [$branch, $user] = $this->branchAndUserWithoutModulePermissions('Jepara', 'JPR', 'planner_only');
        $user->role->permissions()->sync(Permission::where('slug', 'work_planner.view_own')->pluck('id'));
        DanaTalangan::create([
            'branch_id' => $branch->id,
            'created_by' => $user->id,
            'tanggal' => today(),
            'nama_konsumen' => 'Data Rahasia',
            'status' => 'sanggup',
        ]);

        $result = app(AiToolRegistry::class)->execute('get_today_summary', [], $user->fresh('role.permissions'));

        $this->assertArrayHasKey('items', $result['work_planner']);
        $this->assertSame('Anda tidak memiliki izin melihat data Dana Talangan.', $result['dana_talangan']['error']);
        $this->assertSame('Anda tidak memiliki izin melihat data Konsumen Progress.', $result['pipeline']['error']);
        $this->assertArrayNotHasKey('count', $result['dana_talangan']);
        $this->assertArrayNotHasKey('count', $result['pipeline']);
    }

    private function makeProject(Branch $branch, string $name): LeadMaster
    {
        LeadMaster::create([
            'branch_id' => $branch->id,
            'project_name' => $name,
            'is_active' => true,
        ]);

        return LeadMaster::where('branch_id', $branch->id)->where('project_name', $name)->firstOrFail();
    }

    private function makeDanaTalangan(Branch $branch, User $user, string $name, LeadMaster $project, string $projectLabel): DanaTalangan
    {
        DanaTalangan::create([
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'created_by' => $user->id,
            'tanggal' => today(),
            'nama_konsumen' => $name,
            'kav' => 'A-01',
            'project_name' => $projectLabel,
            'status' => 'sanggup',
            'konfirmasi_keuangan' => true,
        ]);

        return DanaTalangan::where('nama_konsumen', $name)->firstOrFail();
    }

    private function branchAndUserWithoutModulePermissions(string $branchName, string $branchCode, string $roleSlug): array
    {
        $role = Role::create(['name' => 'Limited '.$branchCode, 'slug' => $roleSlug, 'is_active' => true]);
        $branch = Branch::create(['name' => $branchName, 'code' => $branchCode, 'is_active' => true]);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);

        return [$branch, $user];
    }

    private function branchAndUser(string $branchName = 'Jepara', string $branchCode = 'JPR'): array
    {
        $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin', 'is_superadmin' => false]);
        $branch = Branch::create(['name' => $branchName, 'code' => $branchCode, 'is_active' => true]);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);

        return [$branch, $user];
    }

    private function superadminUser(): array
    {
        $role = Role::firstOrCreate(['slug' => 'superadmin'], ['name' => 'Superadmin', 'is_superadmin' => true]);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'password_changed_at' => now(),
        ]);

        return [$role, $user];
    }

    /** @return array{0: Branch, 1: User, 2: SalesLead, 3: User} */
    private function br53LeadSearchContext(): array
    {
        $branch = Branch::create(['name' => 'Jepara', 'code' => 'JPR', 'is_active' => true]);
        $project = $this->makeProject($branch, 'Oasis Jepara');
        $role = Role::create(['name' => 'BR53 Coordinator', 'slug' => 'br53_coordinator', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'sales_pocketbook.view_team',
            'sales_pocketbook.export_team',
        ])->pluck('id'));
        $user = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $subject = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $subject->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        $lead = SalesLead::create([
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $subject->id,
            'lead_date' => today(),
            'customer_name' => 'Lead Rahasia',
            'phone' => '081234567890',
            'created_by' => $subject->id,
            'updated_by' => $subject->id,
        ]);

        return [$branch, $user, $lead, $subject];
    }

    private function grantAiLeadAccess(User $grantee, User $subject): AccessGrant
    {
        return AccessGrant::create([
            'grantee_user_id' => $grantee->id,
            'subject_user_id' => $subject->id,
            'module' => 'sales_leads',
            'can_view' => true,
            'can_edit' => false,
            'expires_at' => now()->addDays(2),
            'reason' => 'BR-53',
            'granted_by' => $grantee->id,
        ]);
    }

    private function pipelineCustomer(Branch $branch, string $idKavling, string $name, string $stage): void
    {
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => 'data_konsumen',
            'row_hash' => 'konsumen-'.$branch->id.'-'.$idKavling,
            'row_data' => ['id_kavling' => $idKavling, 'nama_konsumen' => $name, 'project_name' => 'Oasis '.$branch->name],
        ]);
        KonsumenProgressSheetRow::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-'.$branch->id,
            'sheet_name' => $stage,
            'row_hash' => $stage.'-'.$branch->id.'-'.$idKavling,
            'row_data' => ['id_kavling' => $idKavling],
        ]);
    }
}
