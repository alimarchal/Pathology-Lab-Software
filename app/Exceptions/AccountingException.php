<?php

namespace App\Exceptions;

/** An accounting rule said no (unbalanced entry, closed period, missing account role ...). Renders like every other LabRuleViolation. */
class AccountingException extends LabRuleViolation {}
