<?php

use App\Models\Discount;
use App\Models\PhoneVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
});

it('требует верификацию телефона при создании заказа', function () {
    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'customer_email' => 'test@example.com',
        'delivery_type' => 'delivery',
        'delivery_address' => 'ул. Тестовая, 123',
        'items' => [
            [
                'type' => 'bowl',
                'name' => 'Тестовое блюдо',
                'price' => 15.50,
                'quantity' => 2,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors('verification_request_id');
});

it('не позволяет создать заказ без верифицированного телефона', function () {
    $verification = PhoneVerification::factory()->create([
        'phone' => '+995555123456',
        'verified' => false,
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'customer_email' => 'test@example.com',
        'delivery_type' => 'delivery',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'name' => 'Тестовое блюдо',
                'price' => 15.50,
                'quantity' => 2,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors('customer_phone');
});

it('позволяет создать заказ с верифицированным телефоном', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'customer_email' => 'test@example.com',
        'delivery_type' => 'delivery',
        'delivery_address' => 'Batumi, ул. Тестовая, 123',
        'delivery_city' => 'Batumi',
        'delivery_street' => 'ул. Тестовая',
        'delivery_house' => '123',
        'comment' => 'Тестовый комментарий',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 2,
                'calories' => 500,
                'products' => ['ingredient1', 'ingredient2'],
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);
    $response->assertJsonStructure([
        'success',
        'message',
        'order' => [
            'id',
            'order_number',
            'total',
            'status',
        ],
    ]);

    $this->assertDatabaseHas('orders', [
        'customer_name' => 'Тестовый Клиент',
        'customer_phone' => '+995555123456',
        'phone_verified' => true,
    ]);
});

it('не позволяет создать заказ с истекшей верификацией', function () {
    $verification = PhoneVerification::factory()->verified()->expired()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors('customer_phone');
});

it('не позволяет использовать чужую верификацию', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555999999',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors('customer_phone');
});

it('сохраняет данные о верификации телефона в заказе', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
                'products' => ['ingredient1'],
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);

    $this->assertDatabaseHas('orders', [
        'customer_phone' => '+995555123456',
        'phone_verified' => true,
    ]);

    $order = \App\Models\Order::latest()->first();
    expect($order->phone_verified_at)->not->toBeNull();
});

it('требует указания типа доставки при создании заказа', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors('delivery_type');
});

it('требует адрес доставки при выборе доставки', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'delivery',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['delivery_city', 'delivery_street']);
});

it('не требует адрес доставки при выборе самовывоза', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
                'products' => ['ingredient1'],
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);

    $this->assertDatabaseHas('orders', [
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
    ]);
});

it('создает нового пользователя и авторизует его при оформлении заказа', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Новый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'customer_email' => 'new@example.com',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);

    // Проверяем что пользователь создан
    $this->assertDatabaseHas('users', [
        'phone' => '+995555123456',
        'name' => 'Новый Клиент',
        'email' => 'new@example.com',
        'role' => 'user',
    ]);

    // Проверяем что пользователь авторизован
    expect(auth()->check())->toBeTrue();
    expect(auth()->user()->phone)->toBe('+995555123456');

    // Проверяем что заказ привязан к созданному пользователю
    $order = \App\Models\Order::latest()->first();
    expect($order->user_id)->toBe(auth()->id());
});

it('авторизует существующего пользователя по телефону при оформлении заказа', function () {
    // Создаем существующего пользователя
    $existingUser = \App\Models\User::factory()->create([
        'phone' => '+995555123456',
        'name' => 'Существующий Клиент',
        'email' => 'existing@example.com',
    ]);

    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Другое Имя',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);

    // Проверяем что новый пользователь НЕ создан
    expect(\App\Models\User::count())->toBe(1);

    // Проверяем что авторизован существующий пользователь
    expect(auth()->check())->toBeTrue();
    expect(auth()->id())->toBe($existingUser->id);

    // Проверяем что заказ привязан к существующему пользователю
    $order = \App\Models\Order::latest()->first();
    expect($order->user_id)->toBe($existingUser->id);
});

it('генерирует email-заглушку если email не указан при создании пользователя', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Клиент без email',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);

    // Проверяем что создан пользователь с email-заглушкой
    $this->assertDatabaseHas('users', [
        'phone' => '+995555123456',
        'email' => '995555123456@bowlance.ge',
    ]);
});

it('требует подтверждения при попытке переключения на другого пользователя', function () {
    // Создаем двух пользователей
    $currentUser = \App\Models\User::factory()->create([
        'phone' => '+995555111111',
    ]);

    $targetUser = \App\Models\User::factory()->create([
        'phone' => '+995555222222',
    ]);

    // Авторизуем первого пользователя
    $this->actingAs($currentUser);

    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555222222',
    ]);

    $orderData = [
        'customer_name' => 'Тест',
        'personal_data_consent' => true,
        'customer_phone' => '+995555222222',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(409);
    $response->assertJson([
        'success' => false,
        'requires_confirmation' => true,
    ]);
    $response->assertJsonStructure([
        'message',
        'target_user' => ['id', 'name', 'phone'],
    ]);

    // Заказ не должен быть создан
    expect(\App\Models\Order::count())->toBe(0);

    // Текущий пользователь должен остаться авторизованным
    expect(auth()->id())->toBe($currentUser->id);
});

it('переключает пользователя после подтверждения', function () {
    // Создаем двух пользователей
    $currentUser = \App\Models\User::factory()->create([
        'phone' => '+995555111111',
    ]);

    $targetUser = \App\Models\User::factory()->create([
        'phone' => '+995555222222',
        'name' => 'Целевой Пользователь',
    ]);

    // Авторизуем первого пользователя
    $this->actingAs($currentUser);

    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555222222',
    ]);

    $orderData = [
        'customer_name' => 'Тест',
        'personal_data_consent' => true,
        'customer_phone' => '+995555222222',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'confirm_switch_user' => true,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);

    // Проверяем что пользователь переключился
    expect(auth()->id())->toBe($targetUser->id);

    // Проверяем что заказ создан и привязан к целевому пользователю
    $order = \App\Models\Order::latest()->first();
    expect($order->user_id)->toBe($targetUser->id);
});

it('не требует подтверждения если телефон принадлежит текущему пользователю', function () {
    $user = \App\Models\User::factory()->create([
        'phone' => '+995555123456',
    ]);

    // Авторизуем пользователя
    $this->actingAs($user);

    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тест',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);

    // Проверяем что заказ создан
    $order = \App\Models\Order::latest()->first();
    expect($order->user_id)->toBe($user->id);

    // Проверяем что пользователь остался тем же
    expect(auth()->id())->toBe($user->id);
});

it('применяет скидку за самовывоз при создании заказа', function () {
    Discount::factory()->create([
        'size' => 10,
        'type' => \App\Enums\DiscountType::Percent,
        'scope' => \App\Enums\DiscountScope::Pickup,
        'is_active' => true,
    ]);

    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 100,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);
    $response->assertJsonPath('order.total', '90.00');

    $order = \App\Models\Order::latest()->first();
    expect((float) $order->subtotal)->toBe(90.0);
    expect((float) $order->total)->toBe(90.0);
});

it('корректно рассчитывает сумму боула с продуктами в количестве больше 1', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Авторский боул',
                'price' => 30.00,
                'quantity' => 2,
                'calories' => 600,
                'products' => [
                    ['id' => 10, 'name' => 'Рис', 'price' => 5.00, 'quantity' => 2, 'calories' => 200],
                    ['id' => 11, 'name' => 'Курица', 'price' => 10.00, 'quantity' => 1, 'calories' => 165],
                ],
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);

    $order = \App\Models\Order::latest()->first();
    expect((float) $order->subtotal)->toBe(60.0);
    expect((float) $order->total)->toBe(60.0);

    $item = $order->items->first();
    expect($item->quantity)->toBe(2);
    expect($item->bowl_products)->not->toBeEmpty();
    expect($item->bowl_products[0]['name'])->toBe('Рис');
    expect($item->bowl_products[0]['quantity'])->toBe(2);
});

it('сохраняет delivery_city, delivery_street, delivery_house в адресе пользователя при создании заказа', function () {
    $user = \App\Models\User::factory()->create([
        'phone' => '+995555123456',
    ]);

    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'delivery',
        'delivery_address' => 'Batumi, Agmashenebeli 50',
        'delivery_city' => 'Batumi',
        'delivery_street' => 'Agmashenebeli',
        'delivery_house' => '50',
        'entrance' => '2',
        'floor' => '3',
        'apartment' => '14',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $this->actingAs($user)->postJson('/orders', $orderData)->assertStatus(201);

    $this->assertDatabaseHas('user_addresses', [
        'user_id' => $user->id,
        'delivery_city' => 'Batumi',
        'delivery_street' => 'Agmashenebeli',
        'delivery_house' => '50',
        'entrance' => '2',
        'floor' => '3',
        'apartment' => '14',
    ]);
});

it('создаёт доставку в Wolt Drive для заказа с доставкой', function () {
    $baseUrl = 'https://daas-public-api.development.dev.woltapi.com';
    $venueId = 'test-venue-id';
    config()->set('wolt.drive.enabled', true);
    config()->set('wolt.drive.base_url', $baseUrl);
    config()->set('wolt.drive.token', 'test-token');
    config()->set('wolt.drive.mode', 'venueful');
    config()->set('wolt.drive.venue_id', $venueId);
    config()->set('wolt.drive.pickup.name', 'Bowlance Test');
    config()->set('wolt.drive.pickup.phone', '+995500000001');
    config()->set('wolt.drive.pickup.address', 'Tbilisi, Test 1');
    config()->set('wolt.drive.pickup.lat', 41.6938);
    config()->set('wolt.drive.pickup.lng', 44.8015);

    $promiseResponse = [
        'id' => 'promise-123',
        'is_binding' => true,
        'dropoff' => [
            'location' => [
                'formatted_address' => 'ул. Тестовая, 123',
                'coordinates' => ['lat' => 41.7, 'lon' => 44.8],
            ],
        ],
        'price' => ['amount' => 500, 'currency' => 'GEL'],
    ];

    Http::fake([
        $baseUrl.'/v1/venues/'.$venueId.'/shipment-promises' => Http::response($promiseResponse, 200),
        $baseUrl.'/v1/venues/'.$venueId.'/deliveries' => Http::response([
            'id' => 'wolt-delivery-123',
            'status' => 'INFO_RECEIVED',
            'tracking' => [
                'url' => 'https://tracking.wolt.test/123',
            ],
        ], 201),
    ]);

    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'customer_email' => 'test@example.com',
        'delivery_type' => 'delivery',
        'delivery_address' => 'Batumi, ул. Тестовая, 123',
        'delivery_city' => 'Batumi',
        'delivery_street' => 'ул. Тестовая',
        'delivery_house' => '123',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201)
        ->assertJsonPath('order.wolt_delivery_id', 'wolt-delivery-123')
        ->assertJsonPath('order.wolt_tracking_url', 'https://tracking.wolt.test/123');

    Http::assertSent(function ($request) {
        $url = $request->url();

        return ($url === 'https://daas-public-api.development.dev.woltapi.com/v1/venues/test-venue-id/shipment-promises'
                || $url === 'https://daas-public-api.development.dev.woltapi.com/v1/venues/test-venue-id/deliveries')
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-token');
    });

    $this->assertDatabaseHas('orders', [
        'wolt_delivery_id' => 'wolt-delivery-123',
        'wolt_status' => 'INFO_RECEIVED',
        'wolt_tracking_url' => 'https://tracking.wolt.test/123',
    ]);
});

it('позволяет создать заказ с методом callback без верификации телефона', function () {
    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'customer_email' => 'test@example.com',
        'delivery_type' => 'delivery',
        'delivery_city' => 'Batumi',
        'delivery_street' => 'ул. Тестовая',
        'delivery_house' => '10',
        'verification_method' => 'callback',
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(201);
    $response->assertJson([
        'success' => true,
        'order' => [
            'needs_callback' => true,
        ],
    ]);

    $this->assertDatabaseHas('orders', [
        'customer_phone' => '+995555123456',
        'needs_callback' => true,
        'phone_verified' => false,
    ]);
});

it('не позволяет создать заказ без verification_request_id для метода sms', function () {
    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'delivery',
        'delivery_city' => 'Batumi',
        'delivery_street' => 'ул. Тестовая',
        'verification_method' => 'sms',
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $response = $this->postJson('/orders', $orderData);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors('verification_request_id');
});

it('заказ с callback имеет корректные флаги phone_verified и needs_callback', function () {
    $orderData = [
        'customer_name' => 'Клиент Callback',
        'personal_data_consent' => true,
        'customer_phone' => '+995599000111',
        'delivery_type' => 'pickup',
        'verification_method' => 'callback',
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 20.00,
                'quantity' => 2,
            ],
        ],
    ];

    $this->postJson('/orders', $orderData)->assertStatus(201);

    $order = \App\Models\Order::where('customer_phone', '+995599000111')->first();

    expect($order->needs_callback)->toBeTrue();
    expect($order->phone_verified)->toBeFalse();
    expect($order->phone_verified_at)->toBeNull();
});

it('позволяет создать заказ на самовывоз без верификации телефона', function () {
    $orderData = [
        'customer_name' => 'Клиент Самовывоз',
        'personal_data_consent' => true,
        'customer_phone' => '+995599000222',
        'delivery_type' => \App\Enums\DeliveryType::Pickup->value,
        'payment_method' => \App\Enums\PaymentMethod::Cash->value,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 18.00,
                'quantity' => 1,
            ],
        ],
    ];

    $this->postJson('/orders', $orderData)->assertCreated();

    $order = \App\Models\Order::where('customer_phone', '+995599000222')->first();

    expect($order)->not->toBeNull()
        ->and($order->delivery_type)->toBe(\App\Enums\DeliveryType::Pickup)
        ->and($order->payment_method)->toBe(\App\Enums\PaymentMethod::Cash)
        ->and($order->phone_verified)->toBeFalse()
        ->and($order->phone_verified_at)->toBeNull()
        ->and($order->needs_callback)->toBeFalse();
});

it('позволяет создать заказ в заведении без верификации телефона', function () {
    $orderData = [
        'customer_name' => 'Клиент В заведении',
        'personal_data_consent' => true,
        'customer_phone' => '+995599000333',
        'delivery_type' => \App\Enums\DeliveryType::DineIn->value,
        'payment_method' => \App\Enums\PaymentMethod::Cash->value,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 18.00,
                'quantity' => 1,
            ],
        ],
    ];

    $this->postJson('/orders', $orderData)->assertCreated();

    $order = \App\Models\Order::where('customer_phone', '+995599000333')->first();

    expect($order)->not->toBeNull()
        ->and($order->delivery_type)->toBe(\App\Enums\DeliveryType::DineIn)
        ->and((float) $order->delivery_fee)->toBe(0.0)
        ->and($order->phone_verified)->toBeFalse()
        ->and($order->phone_verified_at)->toBeNull()
        ->and($order->needs_callback)->toBeFalse();
});

it('по-прежнему требует верификацию телефона для доставки', function () {
    $orderData = [
        'customer_name' => 'Клиент Доставка',
        'personal_data_consent' => true,
        'customer_phone' => '+995599000333',
        'delivery_type' => \App\Enums\DeliveryType::Delivery->value,
        'delivery_city' => 'Batumi',
        'delivery_street' => 'ул. Тестовая',
        'delivery_house' => '10',
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 18.00,
                'quantity' => 1,
            ],
        ],
    ];

    $this->postJson('/orders', $orderData)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('verification_request_id');
});

it('сохраняет способ оплаты наличными по умолчанию', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $this->postJson('/orders', $orderData)->assertStatus(201);

    $order = \App\Models\Order::latest()->first();
    expect($order->payment_method)->toBe(\App\Enums\PaymentMethod::Cash);
});

it('сохраняет способ оплаты банковским переводом для доставки', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'delivery',
        'delivery_city' => 'Batumi',
        'delivery_street' => 'Test Street',
        'delivery_house' => '12',
        'payment_method' => 'bank_transfer',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $this->postJson('/orders', $orderData)->assertStatus(201);

    $order = \App\Models\Order::latest()->first();
    expect($order->payment_method)->toBe(\App\Enums\PaymentMethod::BankTransfer);
});

it('отклоняет некорректный способ оплаты', function () {
    $verification = PhoneVerification::factory()->verified()->create([
        'phone' => '+995555123456',
    ]);

    $orderData = [
        'customer_name' => 'Тестовый Клиент',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'payment_method' => 'bitcoin',
        'verification_request_id' => $verification->request_id,
        'items' => [
            [
                'type' => 'bowl',
                'id' => 1,
                'name' => 'Тестовый боул',
                'price' => 15.50,
                'quantity' => 1,
            ],
        ],
    ];

    $this->postJson('/orders', $orderData)->assertStatus(422)
        ->assertJsonValidationErrors('payment_method');
});
