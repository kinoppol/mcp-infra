<?php
declare(strict_types=1);

if (!function_exists('h')) {
    /** escape HTML */
    function h(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
