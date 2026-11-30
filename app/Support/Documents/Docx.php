<?php

namespace App\Support\Documents;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Подстановка значений в DOCX, как в генераторе документов Битрикс24.
 *
 * Подстановка — {Имя} или {Имя~модификатор} в тексте. Word часто режет
 * текст на куски (правописание, форматирование), поэтому сначала каждая
 * подстановка собирается в один кусок. Строка таблицы (или абзац вне
 * таблицы) с подстановками списка ({ProductsProductName}, {TaxesTaxValue})
 * повторяется для каждого товара или налога. Картинка, у которой имя или
 * описание — подстановка ({MyCompanyUfStamp}), меняется на картинку из
 * значения или убирается.
 */
class Docx
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const PLACEHOLDER = '#\{([A-Za-z][A-Za-z0-9_.]*)(?:~([^{}]*))?\}#u';

    /**
     * @param  \Closure(string $name, string $modifier): (string|null)  $value  значение подстановки
     * @param  \Closure(string $list): array<int, \Closure(string, string): ?string>  $list  строки списка (Products, Taxes)
     * @param  \Closure(string $name): ?string  $image  путь к картинке или null — убрать
     */
    public static function render(string $source, string $target, \Closure $value, \Closure $list, \Closure $image): void
    {
        if (! copy($source, $target)) {
            throw new RuntimeException('Не получилось скопировать шаблон');
        }
        $zip = new ZipArchive;
        if ($zip->open($target) !== true) {
            throw new RuntimeException('Шаблон — не файл Word (DOCX)');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (! preg_match('~^word/(document|header\d*|footer\d*)\.xml$~', $name)) {
                    continue;
                }
                $xml = $zip->getFromName($name);
                $rels = $zip->getFromName(preg_replace('~^word/(.+)$~', 'word/_rels/$1.rels', $name)) ?: null;
                $media = [];
                $out = self::part($xml, $value, $list, $image, $rels, $media);
                $zip->addFromString($name, $out);
                foreach ($media as $path => $bytes) {
                    $zip->addFromString($path, $bytes);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function part(string $xml, \Closure $value, \Closure $list, \Closure $image, ?string $rels, array &$media): string
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        if (! $doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
            throw new RuntimeException('Шаблон повреждён');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::W);

        foreach (iterator_to_array($xp->query('//w:p')) as $p) {
            self::glue($xp, $p);
        }
        self::lists($xp, $value, $list);
        self::images($doc, $xp, $image, $rels, $media);
        foreach (iterator_to_array($xp->query('//w:t')) as $t) {
            if (str_contains($t->textContent, '{')) {
                self::fill($doc, $t, fn ($name, $mod) => $value($name, $mod));
            }
        }

        return $doc->saveXML();
    }

    /** Собрать подстановки, разрезанные Word на несколько кусков текста. */
    private static function glue(DOMXPath $xp, DOMElement $p): void
    {
        $nodes = iterator_to_array($xp->query('.//w:t', $p));
        if (count($nodes) < 2) {
            return;
        }
        $text = '';
        $starts = [];
        foreach ($nodes as $i => $t) {
            $starts[$i] = mb_strlen($text);
            $text .= $t->textContent;
        }
        if (! str_contains($text, '{') || ! preg_match_all(self::PLACEHOLDER, $text, $m, PREG_OFFSET_CAPTURE)) {
            return;
        }
        $at = function (int $pos) use ($starts): int {
            $found = 0;
            foreach ($starts as $i => $start) {
                if ($start <= $pos) {
                    $found = $i;
                }
            }

            return $found;
        };
        $content = array_map(fn ($t) => $t->textContent, $nodes);
        foreach (array_reverse($m[0]) as [$token, $byte]) {
            $from = mb_strlen(substr($text, 0, $byte));
            $to = $from + mb_strlen($token) - 1;
            $a = $at($from);
            $b = $at($to);
            if ($a === $b) {
                continue;
            }
            $content[$a] = mb_substr($content[$a], 0, $from - $starts[$a]).$token;
            for ($i = $a + 1; $i < $b; $i++) {
                $content[$i] = '';
            }
            $content[$b] = mb_substr($content[$b], $to - $starts[$b] + 1);
        }
        foreach ($nodes as $i => $t) {
            if ($t->textContent !== $content[$i]) {
                $t->nodeValue = '';
                $t->appendChild($t->ownerDocument->createTextNode($content[$i]));
                $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            }
        }
    }

    /** Строки таблицы и абзацы со списками: повторить для каждого элемента. */
    private static function lists(DOMXPath $xp, \Closure $value, \Closure $list): void
    {
        foreach (['Products', 'Taxes'] as $prefix) {
            $seen = [];
            foreach (iterator_to_array($xp->query("//w:t[contains(., '{".$prefix."')]")) as $t) {
                $block = null;
                for ($node = $t->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
                    if ($node->localName === 'tr') {
                        $block = $node;
                        break;
                    }
                }
                if (! $block) {
                    for ($node = $t->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
                        if ($node->localName === 'p') {
                            $block = $node;
                            break;
                        }
                    }
                }
                if (! $block || in_array($block, $seen, true)) {
                    continue;
                }
                $seen[] = $block;
                foreach ($list($prefix) as $item) {
                    $copy = $block->cloneNode(true);
                    foreach (iterator_to_array($xp->query('.//w:t', $copy)) as $one) {
                        if (str_contains($one->textContent, '{')) {
                            self::fill($one->ownerDocument, $one, fn ($name, $mod) => str_starts_with($name, $prefix) ? $item($name, $mod) : $value($name, $mod));
                        }
                    }
                    $block->parentNode->insertBefore($copy, $block);
                }
                $block->parentNode->removeChild($block);
            }
        }
    }

    /** Картинки-подстановки (печать, подпись): заменить файл или убрать рисунок. */
    private static function images(DOMDocument $doc, DOMXPath $xp, \Closure $image, ?string $rels, array &$media): void
    {
        $xp->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
        $xp->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $targets = [];
        if ($rels) {
            $r = new DOMDocument;
            $r->loadXML($rels, LIBXML_NONET);
            foreach ($r->getElementsByTagName('Relationship') as $one) {
                $targets[$one->getAttribute('Id')] = 'word/'.ltrim($one->getAttribute('Target'), '/');
            }
        }
        foreach (iterator_to_array($xp->query('//wp:docPr')) as $pr) {
            $label = $pr->getAttribute('name').' '.$pr->getAttribute('descr');
            if (! preg_match(self::PLACEHOLDER, $label, $m)) {
                continue;
            }
            $drawing = $pr;
            while ($drawing && ! ($drawing instanceof DOMElement && $drawing->localName === 'drawing')) {
                $drawing = $drawing->parentNode;
            }
            if (! $drawing) {
                continue;
            }
            $file = $image($m[1]);
            $blip = $xp->query('.//a:blip', $drawing)->item(0);
            $embed = $blip?->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed');
            if ($file && is_file($file) && $embed && isset($targets[$embed])) {
                $media[$targets[$embed]] = self::png($file);
                $pr->setAttribute('name', 'Picture');
                $pr->setAttribute('descr', '');
            } else {
                $drawing->parentNode->removeChild($drawing);
            }
        }
    }

    /** Картинка в PNG (в шаблоне на её месте лежит .png). */
    private static function png(string $file): string
    {
        $bytes = (string) file_get_contents($file);
        if (str_starts_with($bytes, "\x89PNG")) {
            return $bytes;
        }
        $img = @imagecreatefromstring($bytes);
        if (! $img) {
            return $bytes;
        }
        imagesavealpha($img, true);
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    /** Заменить подстановки в куске текста; переводы строк — разрывы строки Word. */
    private static function fill(DOMDocument $doc, DOMElement $t, \Closure $value): void
    {
        $text = preg_replace_callback(self::PLACEHOLDER, fn ($m) => (string) ($value($m[1], $m[2] ?? '') ?? ''), $t->textContent);
        $lines = preg_split("~\r\n|\r|\n~", $text);
        $t->nodeValue = '';
        $t->appendChild($doc->createTextNode(array_shift($lines)));
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $after = $t;
        foreach ($lines as $line) {
            $br = $doc->createElementNS(self::W, 'w:br');
            $next = $doc->createElementNS(self::W, 'w:t');
            $next->appendChild($doc->createTextNode($line));
            $next->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $after->parentNode->insertBefore($br, $after->nextSibling);
            $br->parentNode->insertBefore($next, $br->nextSibling);
            $after = $next;
        }
    }

    /** Все подстановки шаблона (для проверки и подсказок). */
    public static function placeholders(string $file): array
    {
        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            return [];
        }
        $found = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('~^word/(document|header\d*|footer\d*)\.xml$~', $name)) {
                $text = preg_replace('~<w:p[ >]~', "\n$0", (string) $zip->getFromName($name));
                $text = html_entity_decode(strip_tags(preg_replace('~<wp:docPr[^>]*name="([^"]*)"~', '$1', $text)), ENT_QUOTES | ENT_XML1);
                preg_match_all(self::PLACEHOLDER, $text, $m);
                $found = array_merge($found, $m[1]);
            }
        }
        $zip->close();

        return array_values(array_unique($found));
    }
}
