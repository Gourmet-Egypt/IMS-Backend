<?php

namespace App\Http\Resources\App\PurchaseOrder;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PurchaseOrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ID,
            'title' => $this->POTitle,
            'store_id' => $this->OtherStoreID,
            'status' => $this->Status,
            'is_bonus' => $this->isBonus(),
            'created_at' => $this->DateCreated->format('Y-m-d'),
            'entities' => PurchaseOrderEntryResource::collection($this->whenLoaded('entries')),
        ];
    }
}
