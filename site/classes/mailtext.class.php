<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

/** Prepare editor content for plain notification bodies and template values. */
final class JemMailText
{
    /** HTML mail escapes this text at rendering time, never during conversion. */
    public static function fromHtml(?string $html): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $html);
        $text = preg_replace('~<!--.*?-->|<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $text);

        // Keep Joomla content plugin tags out of mail without executing them.
        $text = preg_replace('/\{[^{}\n]+\}/', '', $text);

        $text = preg_replace_callback(
            '~<a\b[^>]*?\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))[^>]*>(.*?)</a\s*>~is',
            static function (array $match): string {
                $url = trim($match[1] . $match[2] . $match[3]);
                $label = $match[4];
                $plainLabel = trim(strip_tags($label));
                $unsupportedScheme = preg_match('~^(?!https?:|mailto:|tel:)[a-z][\w+.-]*:~i', $url);
                if ($url === '' || $url === $plainLabel || $unsupportedScheme) {
                    return $label;
                }

                return $plainLabel === '' ? $url : $label . ' (' . $url . ')';
            },
            $text
        );

        $blocks = '~<br\b[^>]*>|</?(?:p|div|li|[ou]l|tr|h[1-6]|blockquote|section|pre)\b[^>]*>~i';
        $text = preg_replace($blocks, "\n", $text);
        $text = preg_replace('~</t[dh]\s*>~i', ' ', $text);

        // Decode once, after stripping markup, so literal &lt;tags&gt; remain visible.
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        return trim(preg_replace('/[ \t]*\n[ \t\n]*/', "\n", $text));
    }
}
