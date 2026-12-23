<?php

declare(strict_types=1);

namespace OpenSpout\Writer\XLSX\Options;

enum PageOrder: string
{
    case DOWN_THEN_OVER = 'downThenOver';
    case OVER_THEN_DOWN = 'overThenDown';
}
