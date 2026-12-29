<?php

namespace App\Http\Requests\App\TransferRequest;

use App\Enums\TransferRequestTypeEnum;
use App\Traits\Responses;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class StoreTransferRequest extends FormRequest
{
    use Responses;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Validation rules.
     */
    public function rules(): array
    {
        $currentUserStoreId = auth()->user()?->store_id;
        $type = $this->input('type');

        return [
            'title' => ['sometimes', 'string', 'max:50'],

            'type' => [
                'required',
                'string',
                Rule::in(array_column(TransferRequestTypeEnum::cases(), 'value'))
            ],

            'other_store_id' => [
                Rule::requiredIf(!in_array($type, [
                    TransferRequestTypeEnum::PO->value,
                    TransferRequestTypeEnum::ReturnToSupplier->value,
                ], true)),
                'nullable',
                'exists:Store,ID',
                'integer',
                function ($attribute, $value, $fail) use ($currentUserStoreId) {
                    if ($value && $value == $currentUserStoreId) {
                        $fail('Cannot transfer from your own store');
                    }
                }
            ],
            'supplier_id' => [
                Rule::requiredIf(in_array($type, [
                    TransferRequestTypeEnum::PO->value,
                    TransferRequestTypeEnum::ReturnToSupplier->value,
                ], true)),
                'nullable',
                'integer',
                'exists:Supplier,ID',
            ],
            'delivery_date' => [
                'sometimes',
                'date',
                'after_or_equal:today'
            ],
            'is_bonus' => ['sometimes', 'boolean'],

        ];
    }


    /**
     * Custom validation messages.
     */
    public function messages(): array
    {
        return [
            'title.required' => 'A transfer request must have a title.',
            'title.string' => 'The title must be a valid string.',
            'title.max' => 'The title cannot exceed 50 characters.',

            'type.required' => 'Transfer type is required.',
            'type.in' => 'Transfer type must be either TransferOut or TransferIn.',

            'other_store_id.required' => 'You must specify a destination store.',
            'other_store_id.exists' => 'The selected store does not exist.',
            'other_store_id.integer' => 'Invalid store ID format.',

            'supplier_id.required' => 'You must specify a supplier.',
            'supplier_id.exists' => 'The selected supplier does not exist.',
            'supplier_id.integer' => 'Invalid supplier ID format.',
        ];
    }

    /**
     * Handle failed validation.
     */
    protected function failedValidation(Validator $validator)
    {
        $first_error = $validator->errors()->first();

        throw new HttpResponseException(
            $this->error(
                status: 422,
                message: $first_error,
                data: null
            )
        );
    }
}
