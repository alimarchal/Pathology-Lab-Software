<?php

namespace App\Services\Reports\Pdf;

/** Tiny solid triangles as SVG data URIs (font glyphs for arrows are missing in the bundled fonts). Black on white: legible on a greyscale printout. */
final class Arrow
{
    /** @param 'up'|'down'|'flat' $dir */
    public static function img(string $dir, float $mm = 2.2, string $colour = '#000000'): string
    {
        $colour = Text::colour($colour, '#000000');
        $shape = match ($dir) {
            'up' => '<polygon points="5,0.5 9.5,9 0.5,9" fill="'.$colour.'"/>',
            'down' => '<polygon points="0.5,1 9.5,1 5,9.5" fill="'.$colour.'"/>',
            default => '<rect x="0.5" y="3.5" width="9" height="3" fill="'.$colour.'"/>',
        };
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$mm.'mm" height="'.$mm.'mm" viewBox="0 0 10 10">'.$shape.'</svg>';

        return '<img src="data:image/svg+xml;base64,'.base64_encode($svg).'" style="width:'.$mm.'mm; height:'.$mm.'mm" />';
    }
}
