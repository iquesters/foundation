<?php

namespace Iquesters\Foundation\Services\Records;

/**
 * For RecordRules that let someone save who is not in the record's organisation, such as the crew
 * of an event: that one organisation is open to them for this save, once allows() has said yes.
 * Without this only records of the person's own organisations are saved.
 */
interface OfOrganisation
{
    /** The organisation of the record allows() said yes to; null: only the person's own. */
    public function organisationId(): ?int;
}
