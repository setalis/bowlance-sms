<?php

namespace App\Http\Requests;

use App\Enums\DeliveryType;
use App\Enums\OrderMode;
use App\Enums\PaymentMethod;
use App\Models\PhoneVerification;
use App\Models\Setting;
use App\Rules\ValidPhoneNumber;
use App\Support\OrderWindow;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->deliveryType()?->skipsDelivery()) {
            return;
        }

        $this->merge([
            'delivery_address' => null,
            'delivery_city' => null,
            'delivery_street' => null,
            'delivery_house' => null,
            'entrance' => null,
            'floor' => null,
            'apartment' => null,
            'intercom' => null,
            'courier_comment' => null,
            'receiver_phone' => null,
            'leave_at_door' => false,
        ]);
    }

    public function rules(): array
    {
        return [
            'customer_name' => 'required|string|max:255',
            'customer_phone' => ['required', 'string', 'max:20', new ValidPhoneNumber],
            'customer_email' => 'nullable|email|max:255',
            'delivery_type' => ['required', Rule::enum(DeliveryType::class)],
            'delivery_time' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}$/', Rule::in($this->orderWindow()->allSlots())],
            'delivery_address' => 'nullable|string|max:1000',
            'delivery_city' => 'required_if:delivery_type,delivery|nullable|string|max:255',
            'delivery_street' => 'required_if:delivery_type,delivery|nullable|string|max:500',
            'delivery_house' => $this->delivery_type === DeliveryType::Delivery->value
                ? 'required|string|max:50'
                : 'nullable|string|max:50',
            'comment' => 'nullable|string|max:1000',
            'promo_code' => 'nullable|string|max:100',
            'payment_method' => 'nullable|in:cash,bank_transfer',
            'verification_method' => 'nullable|in:sms,telegram,callback',
            'verification_request_id' => [
                Rule::requiredIf(fn (): bool => ! $this->skipsPhoneVerification()),
                'nullable',
                'string',
            ],
            'confirm_switch_user' => 'nullable|boolean',
            'personal_data_consent' => 'accepted',
            'items' => 'required|array|min:1',
            'items.*.type' => 'required|in:dish,bowl,drink,breakfast',
            'items.*.id' => 'required|integer',
            'items.*.name' => 'required|string',
            'items.*.price' => 'required|numeric|min:0',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.calories' => 'nullable|integer',
            'items.*.proteins' => 'nullable|numeric',
            'items.*.fats' => 'nullable|numeric',
            'items.*.carbs' => 'nullable|numeric',
            'items.*.products' => 'nullable|array',
            'items.*.addons' => 'nullable|array',
            'items.*.addons.*.id' => 'required_with:items.*.addons|integer|exists:dish_addons,id',
            'items.*.addons.*.quantity' => 'required_with:items.*.addons|integer|min:1',
            'items.*.addons.*.name' => 'nullable|string',
            'items.*.addons.*.price' => 'nullable|numeric|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'customer_name.required' => 'Необходимо указать имя',
            'customer_phone.required' => 'Необходимо указать номер телефона',
            'customer_email.email' => 'Неверный формат email',
            'delivery_type.required' => 'Необходимо выбрать способ получения',
            'delivery_type.in' => 'Неверный способ получения',
            'delivery_address.max' => 'Адрес доставки слишком длинный',
            'delivery_time.in' => $this->orderWindow()->closedMessage(),
            'delivery_city.required_if' => 'Укажите город',
            'delivery_street.required_if' => 'Укажите улицу и дом',
            'delivery_house.required_if' => 'Укажите номер дома',
            'verification_request_id.required_unless' => 'Требуется верификация номера телефона',
            'verification_method.in' => 'Выбранный способ подтверждения недоступен',
            'personal_data_consent.accepted' => 'Необходимо согласие на обработку персональных данных',
            'items.required' => 'Корзина не может быть пустой',
            'items.min' => 'Необходимо добавить хотя бы один товар',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $mode = OrderMode::resolveForCheckout($this->deliveryType());

            if ($mode === null) {
                $validator->errors()->add('order_mode', 'Сначала выберите способ заказа.');

                return;
            }

            $deliveryType = $this->deliveryType();

            if ($deliveryType !== null && ! $mode->allows($deliveryType)) {
                $validator->errors()->add('delivery_type', 'Способ получения не соответствует выбранному режиму заказа.');

                return;
            }

            $deliveryTime = is_string($this->delivery_time) ? $this->delivery_time : null;

            if (! $this->orderWindow()->accepts($deliveryTime)) {
                $validator->errors()->add('delivery_time', $this->orderWindow()->closedMessage());

                return;
            }

            if (! Setting::get('phone_verification_enabled', true)
                && $this->delivery_type === DeliveryType::Delivery->value
                && $this->verification_method !== 'callback') {
                $validator->errors()->add(
                    'verification_method',
                    'Для доставки доступен только способ «Звонок менеджера»'
                );

                return;
            }

            if ($this->skipsPhoneVerification()) {
                return;
            }

            $verification = PhoneVerification::where('request_id', $this->verification_request_id)->first();

            if (! $verification) {
                $validator->errors()->add(
                    'customer_phone',
                    'Номер телефона не прошёл верификацию'
                );

                return;
            }

            $normalizedRequest = PhoneNumber::toE164($this->customer_phone);
            $normalizedStored = PhoneNumber::toE164($verification->phone);
            if ($normalizedRequest === '' || $normalizedRequest !== $normalizedStored) {
                $validator->errors()->add(
                    'customer_phone',
                    'Номер телефона не прошёл верификацию'
                );

                return;
            }

            if (! $verification->verified) {
                $validator->errors()->add(
                    'customer_phone',
                    'Номер телефона не прошёл верификацию'
                );

                return;
            }

            if ($verification->isExpired()) {
                $validator->errors()->add(
                    'customer_phone',
                    'Срок действия верификации истёк. Запросите код повторно'
                );
            }
        });
    }

    protected function passedValidation(): void
    {
        $type = $this->deliveryType();
        if ($type?->skipsDelivery()) {
            $this->merge(['payment_method' => PaymentMethod::Cash->value]);
        }
        OrderMode::restoreFromDeliveryType($type);
    }

    public function deliveryType(): ?DeliveryType
    {
        return is_string($this->delivery_type) ? DeliveryType::tryFrom($this->delivery_type) : null;
    }

    public function skipsPhoneVerification(): bool
    {
        if ($this->verification_method === 'callback') {
            return true;
        }

        return $this->deliveryType()?->skipsDelivery() === true
            && blank($this->verification_request_id);
    }

    public function orderWindow(): OrderWindow
    {
        return app(OrderWindow::class);
    }

    public function fulfillAt(): ?Carbon
    {
        $deliveryTime = is_string($this->delivery_time) ? $this->delivery_time : null;

        return $this->orderWindow()->fulfillAt($deliveryTime);
    }
}
