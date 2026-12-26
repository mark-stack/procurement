<?php

namespace App\Exceptions;


/**
 * A saved nest whose cuts rows do not account for every part it planned. Thrown inside the
 * StartQuoting transaction so the batch rolls back rather than existing with a trail that has holes.
 */
class CutTrailIncompleteException extends UnorderableNestException {}
