<?php

declare(strict_types=1);

namespace App;

enum BlockTraversal
{
    case SkipChildren;
    case ReadChildren;
    case FinishAfterChildren;
}
