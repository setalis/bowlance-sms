<?php

use App\Enums\DeliveryType;
use App\Enums\DiscountScope;
use App\Enums\DiscountType;
use App\Enums\OrderMode;
use App\Enums\OrderStatus;
use App\Models\Discount;
use App\Models\Dish;
use App\Models\DishCategory;
use App\Models\Drink;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    Http::fake();
});

it('shows the order mode selection screen to a new visitor', function () {
    $this->openCatalogByDefault = false;

    $this->get('/')
        ->assertSuccessful()
        ->assertViewIs('frontend.order-mode')
        ->assertSee(__('frontend.order_mode_onsite'), false)
        ->assertSee(__('frontend.order_mode_delivery'), false)
        ->assertDontSee('storage/images/slider/slider-d-3.webp', false)
        ->assertDontSee('<h1', false);
});

it('saves onsite mode and opens the catalog', function () {
    $response = $this->post(route('order-mode.store'), [
        'order_mode' => OrderMode::Onsite->value,
    ]);

    $response->assertRedirect(route('home'));

    expect(session(OrderMode::SESSION_KEY))->toBe(OrderMode::Onsite->value);

    $this->get(route('home'))->assertSuccessful();
});

it('saves delivery mode and opens the catalog', function () {
    $this->post(route('order-mode.store'), [
        'order_mode' => OrderMode::Delivery->value,
    ])->assertRedirect(route('home'));

    expect(session(OrderMode::SESSION_KEY))->toBe(OrderMode::Delivery->value);
});

it('skips the selection screen when a valid mode is already stored', function () {
    $this->openCatalogByDefault = false;

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Delivery->value]);

    $this->get('/')
        ->assertRedirect(route('home'));
});

it('keeps the selected mode while the session is still alive', function () {
    $this->openCatalogByDefault = false;

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Delivery->value]);

    $this->get('/')
        ->assertRedirect(route('home'));

    expect(session(OrderMode::SESSION_KEY))->toBe(OrderMode::Delivery->value);
});

it('rejects an invalid order mode', function () {
    $this->post(route('order-mode.store'), [
        'order_mode' => 'courier',
    ])->assertSessionHasErrors('order_mode');

    expect(session(OrderMode::SESSION_KEY))->toBeNull();
});

it('opens the catalog with onsite prices from the qr route', function () {
    $category = DishCategory::factory()->create(['is_active' => true]);
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'name_ru' => 'Кинбоул',
        'price' => 80,
        'discount_price' => null,
        'is_active' => true,
    ]);

    Discount::factory()->create([
        'size' => 15,
        'type' => DiscountType::Percent,
        'scope' => DiscountScope::Pickup,
    ]);

    $this->get(route('qr.onsite'))
        ->assertRedirect(route('home'));

    expect(session(OrderMode::SESSION_KEY))->toBe(OrderMode::Onsite->value);

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertSee('68.00')
        ->assertSee($dish->name);
});

it('lets qr entry override a previously selected delivery mode', function () {
    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Delivery->value]);

    $this->get(route('qr.onsite'))->assertRedirect(route('home'));

    expect(session(OrderMode::SESSION_KEY))->toBe(OrderMode::Onsite->value);
});

it('renders a full-width order mode switch below the header', function () {
    $response = $this->withSession([OrderMode::SESSION_KEY => OrderMode::Delivery->value])
        ->get(route('home'));

    $response->assertSuccessful()
        ->assertSee('data-order-mode-switch="bar"', false)
        ->assertSee('data-order-mode-switch="header"', false);

    $html = $response->getContent();
    $barTag = substr($html, strpos($html, 'data-order-mode-switch="bar"') - 120, 180);

    expect($barTag)
        ->toContain('md:hidden')
        ->toContain('w-full')
        ->not->toContain('fixed')
        ->not->toContain('sticky');
});

it('shows delivery prices and onsite prices for the same dish', function () {
    $category = DishCategory::factory()->create(['is_active' => true]);
    Dish::factory()->create([
        'dish_category_id' => $category->id,
        'name_ru' => 'Кинбоул',
        'price' => 80,
        'discount_price' => null,
        'is_active' => true,
    ]);

    Discount::factory()->create([
        'size' => 15,
        'type' => DiscountType::Percent,
        'scope' => DiscountScope::Pickup,
    ]);

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Delivery->value])
        ->get(route('home'))
        ->assertSuccessful()
        ->assertSee('80.00')
        ->assertDontSee('68.00');

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Onsite->value])
        ->get(route('home'))
        ->assertSuccessful()
        ->assertSee('68.00');
});

it('recalculates cart lines for the selected mode', function () {
    $category = DishCategory::factory()->create();
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'price' => 80,
        'discount_price' => null,
    ]);

    Discount::factory()->create([
        'size' => 15,
        'type' => DiscountType::Percent,
        'scope' => DiscountScope::Pickup,
    ]);

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Onsite->value])
        ->postJson(route('cart.reprice'), [
            'items' => [[
                'type' => 'dish',
                'id' => $dish->id,
                'name' => 'Чужая цена',
                'price' => 1,
                'quantity' => 2,
            ]],
        ])
        ->assertSuccessful()
        ->assertJsonPath('items.0.price', 68)
        ->assertJsonPath('total', 136);
});

it('ignores a client submitted price when creating an order', function () {
    $category = DishCategory::factory()->create();
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'price' => 80,
        'discount_price' => null,
        'name_ru' => 'Кинбоул',
    ]);

    Discount::factory()->create([
        'size' => 15,
        'type' => DiscountType::Percent,
        'scope' => DiscountScope::Pickup,
    ]);

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Onsite->value])
        ->postJson(route('orders.store'), [
            'customer_name' => 'Нино',
            'personal_data_consent' => true,
            'customer_phone' => '+995555123456',
            'delivery_type' => 'pickup',
            'items' => [[
                'type' => 'dish',
                'id' => $dish->id,
                'name' => 'Кинбоул',
                'price' => 1,
                'quantity' => 1,
            ]],
        ])
        ->assertCreated()
        ->assertJsonPath('order.total', '68.00');

    expect((float) OrderItem::query()->first()->price)->toBe(68.0);
});

it('keeps the charged item price after catalog prices change', function () {
    $category = DishCategory::factory()->create();
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'price' => 80,
        'discount_price' => null,
    ]);

    $order = Order::create([
        'customer_name' => 'Нино',
        'customer_phone' => '+995555123456',
        'delivery_type' => DeliveryType::Pickup,
        'order_mode' => OrderMode::Onsite,
        'subtotal' => 68,
        'delivery_fee' => 0,
        'total' => 68,
        'status' => OrderStatus::New,
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'item_type' => 'dish',
        'dish_id' => $dish->id,
        'name' => 'Кинбоул',
        'price' => 68,
        'quantity' => 1,
        'subtotal' => 68,
    ]);

    $dish->update(['price' => 120]);
    Discount::factory()->create([
        'size' => 10,
        'type' => DiscountType::Percent,
        'scope' => DiscountScope::Pickup,
    ]);

    expect((float) $order->items()->first()->price)->toBe(68.0);
});

it('rejects checkout when the delivery type does not match the order mode', function () {
    $this->inferOrderModeFromDeliveryType = false;

    $category = DishCategory::factory()->create();
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'price' => 40,
        'discount_price' => null,
    ]);

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Onsite->value])
        ->postJson(route('orders.store'), [
            'customer_name' => 'Нино',
            'personal_data_consent' => true,
            'customer_phone' => '+995555123456',
            'delivery_type' => 'delivery',
            'delivery_city' => 'Batumi',
            'delivery_street' => 'ул. Тестовая',
            'delivery_house' => '1',
            'verification_method' => 'callback',
            'items' => [[
                'type' => 'dish',
                'id' => $dish->id,
                'name' => 'Кинбоул',
                'price' => 40,
                'quantity' => 1,
            ]],
        ])
        ->assertJsonValidationErrors('delivery_type');
});

it('restores the delivery mode from the posted delivery type when the session mode is missing', function () {
    $this->inferOrderModeFromDeliveryType = false;
    $this->openCatalogByDefault = false;
    session()->forget(OrderMode::SESSION_KEY);

    $category = DishCategory::factory()->create();
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'price' => 40,
        'discount_price' => null,
        'name_ru' => 'Кинбоул',
    ]);

    $this->postJson(route('orders.store'), [
        'customer_name' => 'Нино',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'delivery',
        'delivery_city' => 'Batumi',
        'delivery_street' => 'ул. Тестовая',
        'delivery_house' => '1',
        'verification_method' => 'callback',
        'items' => [[
            'type' => 'dish',
            'id' => $dish->id,
            'name' => 'Кинбоул',
            'price' => 1,
            'quantity' => 1,
        ]],
    ])->assertCreated();

    expect(session(OrderMode::SESSION_KEY))->toBe(OrderMode::Delivery->value)
        ->and(Order::query()->first()?->order_mode)->toBe(OrderMode::Delivery);
});

it('creates an order from the session mode when the delivery type is present', function () {
    $this->inferOrderModeFromDeliveryType = false;

    $category = DishCategory::factory()->create();
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'price' => 40,
        'discount_price' => null,
        'name_ru' => 'Кинбоул',
    ]);

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Delivery->value])
        ->postJson(route('orders.store'), [
            'customer_name' => 'Нино',
            'personal_data_consent' => true,
            'customer_phone' => '+995555123456',
            'delivery_type' => 'delivery',
            'delivery_city' => 'Batumi',
            'delivery_street' => 'ул. Тестовая',
            'delivery_house' => '1',
            'verification_method' => 'callback',
            'items' => [[
                'type' => 'dish',
                'id' => $dish->id,
                'name' => 'Кинбоул',
                'price' => 1,
                'quantity' => 1,
            ]],
        ])
        ->assertCreated();

    expect(Order::query()->first()?->order_mode)->toBe(OrderMode::Delivery);
});

it('does not persist a restored order mode when checkout validation fails', function () {
    $this->inferOrderModeFromDeliveryType = false;
    $this->openCatalogByDefault = false;
    session()->forget(OrderMode::SESSION_KEY);

    $category = DishCategory::factory()->create();
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'price' => 40,
        'discount_price' => null,
        'name_ru' => 'Кинбоул',
    ]);

    $this->postJson(route('orders.store'), [
        'customer_name' => 'Нино',
        'personal_data_consent' => true,
        'customer_phone' => 'invalid-phone',
        'delivery_type' => 'delivery',
        'delivery_city' => 'Batumi',
        'delivery_street' => 'ул. Тестовая',
        'delivery_house' => '1',
        'verification_method' => 'callback',
        'items' => [[
            'type' => 'dish',
            'id' => $dish->id,
            'name' => 'Кинбоул',
            'price' => 1,
            'quantity' => 1,
        ]],
    ])->assertJsonValidationErrors('customer_phone');

    expect(session(OrderMode::SESSION_KEY))->toBeNull()
        ->and(Order::query()->count())->toBe(0);
});

it('creates an order after a csrf token refresh on a new session', function () {
    $this->inferOrderModeFromDeliveryType = false;
    $this->openCatalogByDefault = false;

    $category = DishCategory::factory()->create();
    $dish = Dish::factory()->create([
        'dish_category_id' => $category->id,
        'price' => 40,
        'discount_price' => null,
        'name_ru' => 'Кинбоул',
    ]);

    $this->flushSession();

    $this->get(route('csrf.token'))
        ->assertSuccessful()
        ->assertJsonStructure(['token']);

    $this->postJson(route('orders.store'), [
        'customer_name' => 'Нино',
        'personal_data_consent' => true,
        'customer_phone' => '+995555123456',
        'delivery_type' => 'pickup',
        'items' => [[
            'type' => 'dish',
            'id' => $dish->id,
            'name' => 'Кинбоул',
            'price' => 1,
            'quantity' => 1,
        ]],
    ])->assertCreated();

    expect(session(OrderMode::SESSION_KEY))->toBe(OrderMode::Onsite->value)
        ->and(Order::query()->first()?->order_mode)->toBe(OrderMode::Onsite);
});

it('sends visitors back to order mode selection from the catalog page markup', function () {
    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Delivery->value])
        ->get(route('home'))
        ->assertSuccessful()
        ->assertSee('window.orderModeUrl', false)
        ->assertSee(json_encode(route('order-mode')), false)
        ->assertSee('bowlance_checkout_draft', false)
        ->assertSee('savedAt: Date.now()', false)
        ->assertSee('restoreCheckoutForm(', false);
});

it('stores courier details and transfer payment only for delivery', function (string $type) {
    $this->inferOrderModeFromDeliveryType = false;
    $dish = Dish::factory()->create(['dish_category_id' => DishCategory::factory()->create()->id]);
    $details = [
        'delivery_city' => 'Batumi',
        'delivery_street' => 'Test Street',
        'delivery_house' => '12',
        'entrance' => '3',
        'floor' => '4',
        'apartment' => '5',
        'intercom' => '67',
        'courier_comment' => 'Ring twice',
        'receiver_phone' => '+995555123457',
    ];

    $this->postJson(route('orders.store'), [
        ...$details,
        'delivery_address' => 'Old address',
        'customer_name' => 'Test',
        'customer_phone' => '+995555123456',
        'personal_data_consent' => true,
        'delivery_type' => $type,
        'verification_method' => $type === 'delivery' ? 'callback' : null,
        'leave_at_door' => true,
        'payment_method' => 'bank_transfer',
        'comment' => 'No onion',
        'promo_code' => 'FRIEND',
        'items' => [[
            'type' => 'dish', 'id' => $dish->id, 'name' => 'Test', 'price' => 10, 'quantity' => 1,
        ]],
    ])->assertCreated();

    $order = Order::query()->sole();
    $delivery = $type === 'delivery';
    expect($order->delivery_type->value)->toBe($type)
        ->and($order->leave_at_door)->toBe($delivery)
        ->and($order->payment_method->value)->toBe($delivery ? 'bank_transfer' : 'cash')
        ->and($order->comment)->toBe('No onion')
        ->and($order->promo_code)->toBe('FRIEND');
    if (! $delivery) {
        expect($order->delivery_address)->toBeNull();
    }
    foreach ($details as $field => $value) {
        expect($order->$field)->toBe($delivery ? $value : null);
    }
})->with(['pickup', 'dine_in', 'delivery']);

it('prices a drink from the catalog instead of the posted price', function () {
    $drink = Drink::factory()->create([
        'price' => 10,
        'discount_price' => null,
        'name_ru' => 'Боржоми',
    ]);

    $this->withSession([OrderMode::SESSION_KEY => OrderMode::Delivery->value])
        ->postJson(route('orders.store'), [
            'customer_name' => 'Нино',
            'personal_data_consent' => true,
            'customer_phone' => '+995555123456',
            'delivery_type' => 'delivery',
            'delivery_city' => 'Batumi',
            'delivery_street' => 'ул. Тестовая',
            'delivery_house' => '1',
            'verification_method' => 'callback',
            'items' => [[
                'type' => 'drink',
                'id' => $drink->id,
                'name' => 'Боржоми',
                'price' => 1,
                'quantity' => 1,
            ]],
        ])
        ->assertCreated();

    expect((float) OrderItem::query()->first()->price)->toBe(10.0);
});
