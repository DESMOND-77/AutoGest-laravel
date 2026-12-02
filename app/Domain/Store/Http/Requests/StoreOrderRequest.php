<?php

namespace App\Domain\Store\Http\Requests;

use App\Domain\Store\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Order::class);
    }

    public function rules(): array
    {
        return [
            'student_id' => ['nullable', Rule::exists('students', 'id')->where('structure_id', $this->user()->structure_id)],
            'customer_name' => ['nullable', 'string', 'max:150', 'required_without:student_id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('structure_id', $this->user()->structure_id)],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ];
    }
}
