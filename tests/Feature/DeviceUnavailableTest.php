<?php

use Bale\Cms\Services\TenantManager;
use Bale\Vada\Jobs\MarkVadaConversationRead;
use Bale\Vada\Jobs\SendVadaMessage;
use Bale\Vada\Livewire\SharedComponents\Chat\Inbox;
use Bale\Vada\Models\VadaConversation;
use Bale\Vada\Models\VadaMessage;
use Bale\Vada\Support\PhoneIndex;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

require_once __DIR__.'/../Support.php';

beforeEach(function () {
    TenantManager::clear();
    Cache::flush();
    config(['vada.index_key' => 'kunci-index-vada-test']);

    Http::preventStrayRequests();
    Http::fake(['gateway.test/*' => Http::response(['code' => 'SUCCESS'], 200)]);
});

afterEach(function () {
    Auth::logout();
    TenantManager::clear();
});

function vadaUnavailableConversation(int $unread = 0): VadaConversation
{
    return VadaConversation::create([
        'contact_phone' => '628123456789',
        'contact_phone_hash' => PhoneIndex::make('628123456789'),
        'last_message_at' => now(),
        'unread_count' => $unread,
        'status' => 'open',
    ]);
}

dataset('unsendable devices', [
    'terputus' => [['is_connected' => false, 'is_logged_in' => false]],
    'terhubung belum login' => [['is_logged_in' => false]],
    'tidak ada di gateway' => [['is_present' => false, 'is_connected' => false, 'is_logged_in' => false]],
    'tanpa jid' => [['jid' => null]],
    'baris sesi hilang' => [null],
]);

it('menolak kirim saat device tidak siap', function (?array $attributes) {
    $conn = vadaTenant();
    vadaChannel();

    if ($attributes !== null) {
        vadaDevice('dev-a', $attributes);
    }

    $user = vadaInboxSession($conn);
    $conversation = vadaUnavailableConversation();

    Queue::fake();

    Livewire::actingAs($user)
        ->test(Inbox::class)
        ->set('conversationId', $conversation->id)
        ->call('sendReply', 'halo')
        ->assertDispatched('toast');

    expect(VadaMessage::query()->count())->toBe(0);

    Queue::assertNothingPushed();
})->with('unsendable devices');

it('mengirim pesan saat device siap', function () {
    $conn = vadaTenant();
    vadaChannel();
    vadaDevice();
    $user = vadaInboxSession($conn);
    $conversation = vadaUnavailableConversation();

    Queue::fake();

    Livewire::actingAs($user)
        ->test(Inbox::class)
        ->set('conversationId', $conversation->id)
        ->call('sendReply', 'halo')
        ->assertNotDispatched('toast');

    expect(VadaMessage::query()->value('body'))->toBe('halo');

    Queue::assertPushed(SendVadaMessage::class);
});

it('menolak tarik pesan saat device tidak siap', function () {
    $conn = vadaTenant();
    vadaChannel();
    vadaDevice('dev-a', ['is_logged_in' => false]);
    $user = vadaInboxSession($conn);
    $conversation = vadaUnavailableConversation();

    $message = VadaMessage::create([
        'conversation_id' => $conversation->id,
        'direction' => 'out',
        'wara_message_id' => 'msg-1',
        'body' => 'halo',
        'status' => VadaMessage::STATUS_DELIVERED,
    ]);

    Livewire::actingAs($user)
        ->test(Inbox::class)
        ->set('conversationId', $conversation->id)
        ->call('deleteMessageForEveryone', $message->id)
        ->assertDispatched('toast');

    expect($message->fresh()->status)->toBe(VadaMessage::STATUS_DELIVERED);

    Http::assertNothingSent();
});

it('tetap membaca riwayat dan menampilkan bantuan generik saat device tidak siap', function () {
    $conn = vadaTenant();
    vadaChannel();
    vadaDevice('dev-a', ['is_connected' => false, 'is_logged_in' => false]);
    $user = vadaInboxSession($conn);
    $conversation = vadaUnavailableConversation();

    VadaMessage::create([
        'conversation_id' => $conversation->id,
        'direction' => 'in',
        'body' => 'pesan lama tetap terbaca',
        'status' => VadaMessage::STATUS_RECEIVED,
    ]);

    Livewire::actingAs($user)
        ->test(Inbox::class)
        ->set('conversationId', $conversation->id)
        ->assertSee('pesan lama tetap terbaca')
        ->assertSee(__('Nomor WhatsApp layanan sedang tidak tersedia.'))
        ->assertSee('https://wa.me/'.config('vada.support_whatsapp'), false)
        ->assertDontSee('Device Vada')
        ->assertSee('wire:poll', false);
});

it('melewati tanda dibaca saat device tidak siap', function () {
    $conn = vadaTenant();
    vadaChannel();
    vadaDevice('dev-a', ['is_connected' => false, 'is_logged_in' => false]);
    $user = vadaInboxSession($conn);
    $conversation = vadaUnavailableConversation(2);

    VadaMessage::create([
        'conversation_id' => $conversation->id,
        'direction' => 'in',
        'wara_message_id' => 'in-1',
        'body' => 'halo',
        'status' => VadaMessage::STATUS_RECEIVED,
    ]);

    Queue::fake();

    Livewire::actingAs($user)
        ->test(Inbox::class)
        ->set('conversationId', $conversation->id)
        ->assertSee('halo');

    Queue::assertNotPushed(MarkVadaConversationRead::class);
});
