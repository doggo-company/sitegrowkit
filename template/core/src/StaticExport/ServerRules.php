<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticExport;

/**
 * 公開先のサーバーに合わせて足す設定ファイル。**選んだときだけ**足す。
 *
 * XServer は URL ごとに応答をためる。切り替えが一瞬でも、ためた時刻がページごとに違うので、
 * 訪問者には新旧の料金が混ざって見える。HTML は毎回確かめさせ、中身で名前が変わる物だけ長く持たせる。
 *
 * 公開フォルダの直下には置かない。そこには、サーバーの管理画面が書いた `.htaccess` があり得る。
 */
final class ServerRules
{
    public const XSERVER = 'xserver';

    private const PAGE = "<IfModule mod_headers.c>\nHeader set Cache-Control \"no-cache\"\n</IfModule>\n";

    private const ASSET = "<IfModule mod_headers.c>\nHeader set Cache-Control \"public, max-age=31536000, immutable\"\n</IfModule>\n";

    /**
     * @param  list<string>  $paths  書き出したファイル
     * @return array<string, string>
     */
    public static function for(string $server, array $paths): array
    {
        if ($server !== self::XSERVER) {
            return [];
        }

        $rules = [];
        foreach ($paths as $path) {
            // 下の階層には上の階層の設定が効くので、いちばん上のフォルダにだけ置く
            $top = explode('/', $path, 2)[0];
            $rules[$top.'/.htaccess'] = $top === StaticPackage::ASSETS ? self::ASSET : self::PAGE;
        }

        return $rules;
    }
}
