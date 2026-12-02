<?php

namespace Folklore\Http\Resources;

use Folklore\Contracts\Entities\AudioMetadata;
use Folklore\Contracts\Entities\DocumentMetadata;
use Folklore\Contracts\Entities\ImageMetadata;
use Folklore\Contracts\Entities\VideoMetadata;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @deprecated Only the legacy (1.1) shape of `MediaResource` uses it
 * (`site.medias.resource = legacy`). Removed in 3.0 with that shape.
 */
class MediaMetadataResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $hasDuration =
            $this->resource instanceof AudioMetadata || $this->resource instanceof VideoMetadata;
        $hasSize =
            $this->resource instanceof VideoMetadata || $this->resource instanceof ImageMetadata;
        $hasPagesCount = $this->resource instanceof DocumentMetadata;

        return [
            'filename' => $this->filename(),
            'size' => $this->size(),
            'mime' => $this->mime(),
            'duration' => $this->when($hasDuration, function () {
                return $this->duration();
            }),
            'pagesCount' => $this->when($hasPagesCount, function () {
                return $this->pagesCount();
            }),
            $this->mergeWhen($hasSize, function () {
                return [
                    'width' => $this->width(),
                    'height' => $this->height(),
                ];
            }),
        ];
    }
}
