<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticExport;

/** 書き出しを止める理由。**文言に鍵や下書きの中身を入れない**（場所だけを言う） */
final class StaticExportFailed extends \RuntimeException {}
