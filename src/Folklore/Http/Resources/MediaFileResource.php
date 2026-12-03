<?php

namespace Folklore\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @deprecated Only the legacy (1.1) shape of `MediaResource` uses it
 * (`site.medias.resource = legacy`). Removed in 3.0 with that shape.
 */
class MediaFileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id(),
            'handle' => $this->handle(),
            'name' => $this->name(),
            'url' => $this->url(),
            'mime' => $this->mime(),
            'size' => $this->size(),
        ];
    }
}
