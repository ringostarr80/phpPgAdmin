<?php

declare(strict_types=1);

namespace PhpPgAdmin\WebsiteComponents;

use PhpPgAdmin\Infrastructure\Http\RequestParameter;

/**
 * The version of the object that a form alters, in a hidden field of the form. A form posts its unedited fields too,
 * with the values from when it was opened, which would undo what somebody else changed since. So a page refuses a form
 * with another version than the object has now.
 */
final class FormVersion
{
    private const FIELD_NAME = 'formVersion';

    /**
     * The hidden field with the version. After a failed alter, the form still shows what was entered, so the version
     * stays the one from when the form was opened.
     *
     * @param string $version The current version of the object, which a form that was not posted yet shows.
     */
    public static function buildField(\DOMDocument $dom, string $version): \DOMElement
    {
        $input = $dom->createElement('input');
        $input->setAttribute('type', 'hidden');
        $input->setAttribute('name', self::FIELD_NAME);
        $input->setAttribute('value', RequestParameter::getPostedString(self::FIELD_NAME) ?? $version);

        return $input;
    }

    /**
     * Whether the posted form arrived with its version. In a form with the version as its last field, all the others
     * arrived then too.
     */
    public static function isPosted(): bool
    {
        return !is_null(RequestParameter::getPostedString(self::FIELD_NAME));
    }

    /**
     * @param mixed $shown All that the page reads of the object. A change of something else does not matter, as long as
     *  the alter keeps it.
     * @return string Differs when any of it has changed.
     */
    public static function of(mixed $shown): string
    {
        return hash('sha256', serialize($shown));
    }

    /**
     * Why the posted form must not alter the object, for the message of the page.
     *
     * @param string $version The current version of the object.
     * @return ?string Null for a form that shows the object as it is now.
     */
    public static function refusal(string $version): ?string
    {
        return match (RequestParameter::getPostedString(self::FIELD_NAME)) {
            $version => null,
            // PHP drops all the fields of a form beyond post_max_size, which would look like a form without edits.
            null => _(
                'The fields of the form did not arrive. The form may be larger than PHP accepts (post_max_size).',
            ),
            default => _('It was changed after this form was opened. Open the form again to see its current values.'),
        };
    }
}
