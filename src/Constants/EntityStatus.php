<?php

namespace Iquesters\Foundation\Constants;

class EntityStatus
{
    const UNKNOWN = 'unknown';

    const NEW = 'new';

    const ACTIVE = 'active';

    const APPROVED = 'approved';

    const INACTIVE = 'inactive';

    const DELETED = 'deleted';

    const PUBLISHED = 'published';

    const EXPIRED = 'expired';

    const DRAFT = 'draft';

    /** The master data list of a new table's status, and its choices (Support\MasterList). */
    const LIST = 'entity_status';

    const NAMES = [self::ACTIVE => 'Active', self::INACTIVE => 'Inactive', self::DELETED => 'Deleted'];
}
