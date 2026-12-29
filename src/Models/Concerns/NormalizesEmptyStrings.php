<?php

namespace OpenTally\BagistoTallySync\Models\Concerns;

trait NormalizesEmptyStrings
{
    /**
     * Normalize empty string values to null for multi-database compatibility.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    public function setAttribute($key, $value)
    {
        if (
            is_string($value)
            && $value === ''
            && ! in_array($key, $this->preserveEmptyStringAttributes(), true)
        ) {
            $value = null;
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * Return attribute names that must retain empty strings instead of converting to null.
     *
     * @return array<int, string>
     */
    protected function preserveEmptyStringAttributes(): array
    {
        return [];
    }
}
