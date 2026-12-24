<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WhatsAppBroadcastResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'template' => $this->template,
            'language' => $this->language,
            'parameters' => $this->parameters ?? [],
            'filters' => $this->filters,
            'status' => $this->status,
            'recipients_count' => $this->recipients_count,
            'skipped_count' => $this->skipped_count,
            'error' => $this->error,
            // من withCount في index فقط
            'stats' => $this->when(isset($this->sent_count), fn () => [
                'queued' => (int) $this->queued_count,
                'sent' => (int) $this->sent_count,
                'failed' => (int) $this->failed_count,
            ]),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null),
            'created_at' => $this->created_at,
        ];
    }
}
