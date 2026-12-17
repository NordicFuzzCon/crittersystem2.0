<?php

namespace App\Exception;

/**
 * Raised when a write action is attempted on an SSO-managed user's membership or position in a department.
 */
final class SsoManagedDepartmentChangeException extends \DomainException
{
  public function __construct(string $message = 'This user is managed by SSO and cannot be changed manually in this way.')
  {
    parent::__construct($message);
  }
}
