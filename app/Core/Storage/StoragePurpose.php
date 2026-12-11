<?php

namespace App\Core\Storage;

/**
 * ADR-963 — WHY a file is stored. Decided by server-side business code only, never from a request field.
 *  - optional          : a voluntary deposit ; counted, blocked by the quota ;
 *  - requested         : answers an OPEN request of the employer for that subject and type ; counted, never blocked ;
 *  - legally_due       : a document a server path must deliver (e.g. R1234-9) ; counted, never blocked ;
 *  - system_mandatory  : a regulatory document the system produces (payslip, contract, DSN…) ; counted, never blocked ;
 *  - system_optional   : a durable file the system produces on request ; counted, blocked ;
 *  - temporary         : purged by retention (exports, preparation files) ; outside the commercial quota.
 */
enum StoragePurpose: string
{
    case Optional = 'optional';
    case Requested = 'requested';
    case LegallyDue = 'legally_due';
    case SystemMandatory = 'system_mandatory';
    case SystemOptional = 'system_optional';
    case Temporary = 'temporary';

    public function countsQuota(): bool
    {
        return $this !== self::Temporary;
    }

    public function blockable(): bool
    {
        return in_array($this, [self::Optional, self::SystemOptional], true);
    }
}
