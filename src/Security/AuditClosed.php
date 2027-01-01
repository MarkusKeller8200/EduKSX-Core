<?php

namespace EduKSX\Core\Security;

use RuntimeException;

/**
 * Das Protokoll einer gelöschten Organisation liest niemand mehr, {@see ClosedAudits} (#437).
 *
 * @experimental
 */
final class AuditClosed extends RuntimeException {}
