<?php

namespace App\Services\SitePackages;

use RuntimeException;

/** A change of an agreement or of the catalog that a rule forbids; nothing was written, the message is for the panel. */
final class SiteAgreementRefused extends RuntimeException {}
