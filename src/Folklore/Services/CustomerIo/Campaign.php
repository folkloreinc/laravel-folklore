<?php

namespace Folklore\Services\CustomerIo;

use Folklore\Contracts\Services\CustomerIo\Campaign as CampaignContract;

/**
 * @internal
 */
class Campaign implements CampaignContract
{
    protected $data;

    public function __construct($data)
    {
        $this->data = $data;
    }

    public function id(): string
    {
        return data_get($this->data, 'id');
    }

    public function name(): string
    {
        return data_get($this->data, 'name');
    }
}
