<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticExport;

/**
 * 書き出した物に、出してはいけないものが入っていないかを見る。
 *
 * 見つけたら**場所と種類だけ**を返す。見つけた文字そのものは返さない
 * （画面やログに出すと、そこから漏れる）。
 */
final class LeakScan
{
    private const TEXT_EXTENSIONS = ['html', 'css', 'js', 'svg', 'json', 'txt', 'xml'];

    /** @var array<string, string> 種類 => 正規表現 */
    private const PATTERNS = [
        '内部の住所' => '#(?<![A-Za-z0-9.\-])(?:localhost|127(?:\.\d{1,3}){3}|10(?:\.\d{1,3}){3}|192\.168(?:\.\d{1,3}){2}|172\.(?:1[6-9]|2\d|3[01])(?:\.\d{1,3}){2}|[A-Za-z0-9\-]+\.(?:local|internal|lan))(?![A-Za-z0-9\-]|\.[A-Za-z0-9])#i',
        '手元のファイルの場所' => '#file://|(?<![A-Za-z0-9])/(?:Users|home|var/www)/[A-Za-z0-9]#',
        '鍵' => '#-----BEGIN [A-Z ]*PRIVATE KEY-----|PuTTY-User-Key-File-|\bbase64:[A-Za-z0-9+/]{43}=#',
        'ログイン用の印' => '#name=["\'](?:_token|csrf-token)["\']#i',
    ];

    /**
     * @param  array<string, string>  $files  パス => 中身
     * @return list<string>
     */
    public static function patterns(array $files): array
    {
        $found = [];

        foreach ($files as $path => $bytes) {
            if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::TEXT_EXTENSIONS, true)) {
                continue; // 画像の byte 列は偶然当たる。画像は needles() の完全一致だけで見る
            }

            foreach (self::PATTERNS as $label => $pattern) {
                if (preg_match($pattern, $bytes) !== 0) { // false（読めない）も漏れとして止める
                    $found[] = "{$label}: {$path}";
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, string>  $files
     * @param  list<array{label: string, value: string}>  $needles
     * @return list<string>
     */
    public static function needles(array $files, #[\SensitiveParameter] array $needles): array
    {
        $found = [];

        foreach ($needles as ['label' => $label, 'value' => $value]) {
            $forms = array_unique([
                $value,
                htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                trim((string) json_encode($value), '"'),
            ]);

            foreach ($files as $path => $bytes) {
                foreach ($forms as $form) {
                    if ($form !== '' && self::contains($bytes, $form)) {
                        $found["{$label}: {$path}"] = true;
                    }
                }
            }
        }

        return array_keys($found);
    }

    /** 「98,000円」が「298,000円」の一部に当たらないよう、数字の途中からは数えない */
    private static function contains(string $bytes, string $needle): bool
    {
        $startsWithDigit = ctype_digit($needle[0]);

        for ($at = strpos($bytes, $needle); $at !== false; $at = strpos($bytes, $needle, $at + 1)) {
            if (! $startsWithDigit || $at === 0 || ! str_contains('0123456789,.', $bytes[$at - 1])) {
                return true;
            }
        }

        return false;
    }
}
