<?php
/**
 * Un freno para los `!important` y un índice que no miente.
 * ----------------------------------------------------------------------------
 * Al ordenar el CSS (plan 018, 25/12/2026) se midió regla a regla cuáles ganaban
 * de verdad a algo. Los que quedan ganan casi todos al tema (Astra), a Elementor,
 * a las librerías o a un estilo en línea. Si vuelven a crecer sin control, en un año
 * estamos igual: cambiar un botón obliga a pelearse con tres reglas.
 *
 *   1. Cada hoja tiene un tope, y el tope SOLO BAJA. Si quitas alguno, bájalo.
 *      Si de verdad necesitas uno nuevo (ganar al tema), quita otro o sube el tope
 *      en el mismo cambio, con un comentario en el CSS que diga a quién gana.
 *   2. Toda sección numerada de custom-style.css sale en el índice de la cabecera,
 *      en su orden, y ningún número se repite.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CssImportantTest extends TestCase
{
    public static function topes()
    {
        return array(
            'custom-style' => array('custom-style.css', 652),
            'pasar-lista'  => array('pasar-lista.css', 155),
            'stic-base'    => array('stic-base.css', 19),
        );
    }

    private static function css($file)
    {
        return file_get_contents(dirname(__DIR__) . '/css/' . $file);
    }

    #[DataProvider('topes')]
    public function test_los_important_no_crecen($file, $tope)
    {
        $sinComentarios = preg_replace('~/\*.*?\*/~s', '', self::css($file));
        $hay = preg_match_all('/!\s*important/i', $sinComentarios);

        $this->assertLessThanOrEqual(
            $tope,
            $hay,
            "css/$file tiene $hay `!important` y el tope es $tope. Antes de añadir uno: ¿basta con ir después "
            . 'en la hoja? Solo hace falta contra el tema, Elementor, una librería u otro `!important`.'
        );
        $this->assertGreaterThanOrEqual(
            $tope,
            $hay,
            "Bien: css/$file ha bajado a $hay `!important`. Baja también su tope (era $tope) para que no vuelva a subir."
        );
    }

    public function test_el_indice_de_custom_style_dice_la_verdad()
    {
        $css = self::css('custom-style.css');
        $cabecera = substr($css, 0, strpos($css, '*/'));

        preg_match_all('/^   §(\d+(?:-\d+)?) /m', $cabecera, $indice);
        preg_match_all('~^/\* =+\n   (\d+(?:-\d+)?)\. ~m', $css, $secciones);

        $this->assertNotEmpty($secciones[1]);
        $this->assertSame($secciones[1], $indice[1], 'El índice de la cabecera no coincide con las secciones de la hoja.');
        $this->assertSame(array_unique($secciones[1]), $secciones[1], 'Hay dos secciones con el mismo número.');
    }
}
