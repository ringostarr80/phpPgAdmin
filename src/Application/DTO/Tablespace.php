<?php

declare(strict_types=1);

namespace PhpPgAdmin\Application\DTO;

use PhpPgAdmin\DDD\ValueObjects\Tablespace as ValueObjectTablespace;
use PhpPgAdmin\DDD\ValueObjects\Tablespace\{Comment, Location, Name, Owner};
use PhpPgAdmin\Infrastructure\Http\RequestParameter;

abstract readonly class Tablespace
{
    /**
     * @param array<mixed> $data
     */
    public static function createFromDbArray(array $data): ValueObjectTablespace
    {
        $requiredFields = [
            'spcname',
            'spcowner',
            'spclocation',
        ];

        foreach ($requiredFields as $field) {
            if (!isset($data[$field])) {
                throw new \InvalidArgumentException("Missing field '$field' in data for Tablespace value object.");
            }
        }

        if (!is_string($data['spcname'])) {
            throw new \InvalidArgumentException("Type of field 'spcname' is not string.");
        }

        if (!is_string($data['spcowner'])) {
            throw new \InvalidArgumentException("Type of field 'spcowner' is not string.");
        }

        if (!is_string($data['spclocation'])) {
            throw new \InvalidArgumentException("Type of field 'spclocation' is not string.");
        }

        // NULL for a tablespace without a comment.
        $comment = $data['spccomment'] ?? '';

        if (!is_string($comment)) {
            throw new \InvalidArgumentException("Type of field 'spccomment' is not string.");
        }

        return new ValueObjectTablespace(
            name: new Name($data['spcname']),
            owner: new Owner($data['spcowner']),
            location: new Location($data['spclocation']),
            comment: new Comment($comment),
        );
    }

    /**
     * Reads the fields only from the post, so a link cannot fill them in.
     *
     * @param ?string $shownName The name that the form showed, which stays when it was not edited, or null for a form
     *                           that creates a tablespace.
     */
    public static function createFromFormRequest(?string $shownName = null): ValueObjectTablespace
    {
        $spacename = is_null($shownName)
            ? RequestParameter::getPostedString(ValueObjectTablespace::FORM_ID_NAME)
            : RequestParameter::getEditedString(ValueObjectTablespace::FORM_ID_NAME, $shownName);
        $owner = RequestParameter::getDecodedString(ValueObjectTablespace::FORM_ID_OWNER) ?? '';
        $location = RequestParameter::getPostedString(ValueObjectTablespace::FORM_ID_LOCATION) ?? '';
        $comment = RequestParameter::getText(ValueObjectTablespace::FORM_ID_COMMENT) ?? '';

        return new ValueObjectTablespace(
            name: new Name($spacename ?? ''),
            owner: new Owner($owner),
            location: new Location($location),
            comment: new Comment($comment),
        );
    }
}
