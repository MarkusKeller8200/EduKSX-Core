<?php

namespace EduKSX\Core\Service;

use RuntimeException;

/** Eine Regel der Servicekonten verbietet die Aktion; die Meldung ist für die Person gedacht (deutsch). */
final class ServiceAccountDenied extends RuntimeException {}
