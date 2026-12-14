<?php

namespace Tests\Feature;

use App\Models\Layanan;
use App\Models\Meja;
use App\Models\Queue;
use App\Models\User;
use App\Services\QueueService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_cannot_access_admin_dashboard(): void
    {
        $operator = User::factory()->create(['role' => 'operator']);
        $this->actingAs($operator)->get(route('admin.dashboard'))->assertForbidden();

        $cs = User::factory()->create(['role' => 'cs']);
        $this->actingAs($cs)->get(route('admin.dashboard'))->assertForbidden();
    }

    public function test_admin_can_access_dashboard_and_reports(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('admin.reports.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.reports.print'))->assertOk();
    }

    public function test_admin_can_create_and_update_layanan(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->post(route('admin.layanans.store'), [
            'nama_layanan' => 'Perekaman KTP-el',
            'kode_layanan' => 'KTP',
            'deskripsi' => 'Layanan biometrik',
            'is_active' => true,
        ]);

        $response->assertRedirect(route('admin.layanans.index'));
        $this->assertDatabaseHas('layanans', ['kode_layanan' => 'KTP']);

        $layanan = Layanan::where('kode_layanan', 'KTP')->first();

        $this->actingAs($admin)->put(route('admin.layanans.update', $layanan), [
            'nama_layanan' => 'KTP-el & IKD',
            'kode_layanan' => 'KTP',
            'deskripsi' => 'Update deskripsi',
            'is_active' => true,
        ])->assertRedirect(route('admin.layanans.index'));

        $this->assertDatabaseHas('layanans', ['nama_layanan' => 'KTP-el & IKD']);
    }

    public function test_admin_can_create_operator_and_meja(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        // Create Meja
        $this->actingAs($admin)->post(route('admin.mejas.store'), [
            'nama_meja' => 'Meja 25',
            'nomor_meja' => 25,
        ])->assertRedirect(route('admin.operators.index'));

        $this->assertDatabaseHas('mejas', ['nomor_meja' => 25]);
        $meja = Meja::where('nomor_meja', 25)->first();

        // Create Operator
        $this->actingAs($admin)->post(route('admin.operators.store'), [
            'name' => 'Operator 25',
            'email' => 'operator25@dukcapil.test',
            'password' => 'password123',
            'meja_id' => $meja->id,
        ])->assertRedirect(route('admin.operators.index'));

        $this->assertDatabaseHas('users', ['email' => 'operator25@dukcapil.test', 'meja_id' => $meja->id]);
    }

    public function test_operator_call_and_complete_records_durations_and_operator_id(): void
    {
        $meja = Meja::create(['nomor_meja' => 1, 'nama_meja' => 'Meja 01']);
        $operator = User::factory()->create(['role' => 'operator', 'meja_id' => $meja->id]);

        $service = app(QueueService::class);
        $queue = $service->createFor($meja);

        // Operator calls
        $this->actingAs($operator)->patch(route('operator.queues.update', $queue), [
            'action' => 'call',
        ]);

        $queue->refresh();
        $this->assertSame('called', $queue->status);
        $this->assertSame($operator->id, $queue->operator_id);
        $this->assertNotNull($queue->called_at);

        // Operator completes
        $this->actingAs($operator)->patch(route('operator.queues.update', $queue), [
            'action' => 'complete',
        ]);

        $queue->refresh();
        $this->assertSame('completed', $queue->status);
        $this->assertNotNull($queue->completed_at);
        $this->assertNotNull($queue->serve_duration);
    }

    public function test_cs_can_view_mejas_and_create_ticket(): void
    {
        $layanan = Layanan::firstOrCreate(['kode_layanan' => 'KK'], ['nama_layanan' => 'Kartu Keluarga']);
        $meja = Meja::create(['nomor_meja' => 1, 'nama_meja' => 'Meja 01', 'layanan_id' => $layanan->id]);
        $cs = User::factory()->create(['role' => 'cs']);

        $this->actingAs($cs)->get(route('cs.index'))
            ->assertOk()
            ->assertSee('Meja 01')
            ->assertSee('01');

        $response = $this->actingAs($cs)->postJson(route('cs.queues.store', $meja));
        $response->assertCreated()
            ->assertJsonPath('queue.queue_number', '001')
            ->assertJsonPath('meja', 'Meja 01')
            ->assertJsonPath('nomor_meja', 1)
            ->assertJsonPath('layanan', 'Kartu Keluarga');
    }

    public function test_cs_keeps_called_and_skipped_queues_in_the_active_counter_until_completed(): void
    {
        $meja = Meja::create(['nomor_meja' => 1, 'nama_meja' => 'Meja 01']);
        $cs = User::factory()->create(['role' => 'cs']);

        foreach (['waiting', 'called', 'skipped', 'completed'] as $index => $status) {
            Queue::create([
                'queue_number' => str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'meja_id' => $meja->id,
                'status' => $status,
            ]);
        }

        $this->actingAs($cs)
            ->get(route('cs.index'))
            ->assertOk()
            ->assertViewHas('mejas', function ($mejas) use ($meja) {
                return $mejas->firstWhere('id', $meja->id)->active_count === 3;
            });
    }

    public function test_cs_state_returns_the_current_active_queue_count_for_each_meja(): void
    {
        $meja = Meja::create(['nomor_meja' => 1, 'nama_meja' => 'Meja 01']);
        $cs = User::factory()->create(['role' => 'cs']);

        foreach (['waiting', 'called', 'skipped', 'completed'] as $index => $status) {
            Queue::create([
                'queue_number' => str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'meja_id' => $meja->id,
                'status' => $status,
            ]);
        }

        $this->actingAs($cs)
            ->getJson(route('cs.mejas.state'))
            ->assertOk()
            ->assertJsonPath('mejas.0.id', $meja->id)
            ->assertJsonPath('mejas.0.active_count', 3);

        Queue::where('meja_id', $meja->id)->where('status', 'called')->update(['status' => 'completed']);

        $this->actingAs($cs)
            ->getJson(route('cs.mejas.state'))
            ->assertOk()
            ->assertJsonPath('mejas.0.active_count', 2);
    }

    public function test_reports_show_operator_performance_stats(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $meja = Meja::create(['nomor_meja' => 1, 'nama_meja' => 'Meja 01']);
        $operator = User::factory()->create(['name' => 'Operator Hebat', 'role' => 'operator', 'meja_id' => $meja->id]);

        $service = app(QueueService::class);
        $queue = $service->createFor($meja);

        $this->actingAs($operator)->patch(route('operator.queues.update', $queue), ['action' => 'call']);
        $this->actingAs($operator)->patch(route('operator.queues.update', $queue), ['action' => 'complete']);

        $response = $this->actingAs($admin)->get(route('admin.reports.index'));
        $response->assertOk()
            ->assertSee('Operator Hebat')
            ->assertSee('100%');
    }

    public function test_reports_support_preset_periods_and_breakdowns(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $layanan = Layanan::firstOrCreate(['kode_layanan' => 'KK'], ['nama_layanan' => 'Kartu Keluarga']);
        $meja = Meja::create(['nomor_meja' => 2, 'nama_meja' => 'Meja 02']);
        $operator = User::factory()->create(['name' => 'Operator Dua', 'role' => 'operator', 'meja_id' => $meja->id]);

        $queue = Queue::create([
            'queue_number' => '001',
            'queue_date' => Carbon::today()->toDateString(),
            'meja_id' => $meja->id,
            'layanan_id' => $layanan->id,
            'operator_id' => $operator->id,
            'status' => 'completed',
            'wait_duration' => 60,
            'serve_duration' => 180,
            'called_at' => Carbon::now()->subMinutes(3),
            'completed_at' => Carbon::now(),
        ]);

        // Preset today
        $this->actingAs($admin)->get(route('admin.reports.index', ['periode' => 'today']))
            ->assertOk()
            ->assertSee('Kartu Keluarga')
            ->assertSee('Meja 02')
            ->assertSee('Operator Dua');

        // Preset week
        $this->actingAs($admin)->get(route('admin.reports.index', ['periode' => 'week']))
            ->assertOk()
            ->assertSee('Minggu Ini');

        // Preset month
        $this->actingAs($admin)->get(route('admin.reports.index', ['periode' => 'month']))
            ->assertOk()
            ->assertSee('Bulan Ini');

        // Print view
        $this->actingAs($admin)->get(route('admin.reports.print', ['periode' => 'today']))
            ->assertOk()
            ->assertSee('Kartu Keluarga')
            ->assertSee('Meja 02')
            ->assertSee('Operator Dua');
    }

    public function test_dashboard_displays_realtime_desk_and_service_monitoring(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $layanan = Layanan::firstOrCreate(['kode_layanan' => 'AK-LHR'], ['nama_layanan' => 'Akta Kelahiran']);
        $meja = Meja::create(['nomor_meja' => 3, 'nama_meja' => 'Meja 03']);

        Queue::create([
            'queue_number' => '001',
            'queue_date' => Carbon::today()->toDateString(),
            'meja_id' => $meja->id,
            'layanan_id' => $layanan->id,
            'status' => 'waiting',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));
        $response->assertOk()
            ->assertSee('Akta Kelahiran')
            ->assertSee('Meja 03')
            ->assertSee('1 Antre');
    }

    public function test_admin_can_toggle_meja_status_and_non_admin_forbidden(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);
        $meja = Meja::create(['nomor_meja' => 5, 'nama_meja' => 'Meja 05', 'is_active' => true]);

        // Non-admin forbidden
        $this->actingAs($operator)
            ->patch(route('admin.mejas.toggle', $meja))
            ->assertForbidden();

        // Admin toggles to inactive (operator absent)
        $this->actingAs($admin)
            ->patch(route('admin.mejas.toggle', $meja))
            ->assertRedirect(route('admin.operators.index'));

        $this->assertFalse($meja->fresh()->is_active);

        // Admin toggles back to active
        $this->actingAs($admin)
            ->patch(route('admin.mejas.toggle', $meja))
            ->assertRedirect(route('admin.operators.index'));

        $this->assertTrue($meja->fresh()->is_active);
    }

    public function test_cs_cannot_create_queue_for_inactive_meja(): void
    {
        $cs = User::factory()->create(['role' => 'cs']);
        $meja = Meja::create(['nomor_meja' => 6, 'nama_meja' => 'Meja 06', 'is_active' => false]);

        $response = $this->actingAs($cs)->postJson(route('cs.queues.store', $meja));
        $response->assertStatus(422);

        // Once reactivated, CS can create queue
        $meja->update(['is_active' => true]);
        $responseOk = $this->actingAs($cs)->postJson(route('cs.queues.store', $meja));
        $responseOk->assertCreated();
    }
}
