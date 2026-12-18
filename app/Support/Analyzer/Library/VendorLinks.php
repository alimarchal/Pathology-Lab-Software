<?php

namespace App\Support\Analyzer\Library;

/**
 * Official vendor home pages (domain level only), from general knowledge. In the build environment the proxy blocked every vendor host, so NO link
 * here was reached: all are marked "unchecked". Deep links (manuals, drivers, videos) are deliberately not guessed: ask the vendor or the local
 * distributor for the model's LIS / host-interface manual. Maximum 4 links per model.
 */
final class VendorLinks
{
    private const SITES = [
        'Sysmex' => 'https://www.sysmex.com', 'Mindray' => 'https://www.mindray.com', 'Beckman Coulter' => 'https://www.beckmancoulter.com', 'Abbott' => 'https://www.corelaboratory.abbott', 'Horiba' => 'https://www.horiba.com',
        'Erba / Transasia' => 'https://www.erbamannheim.com', 'URIT' => 'https://www.urit.com', 'Dymind' => 'https://www.dymind.com', 'Diatron' => 'https://www.diatron.com', 'Nihon Kohden' => 'https://www.nihonkohden.com',
        'Orphee' => 'https://www.orphee-medical.com', 'Rayto' => 'https://www.rayto.com', 'Roche' => 'https://diagnostics.roche.com', 'Siemens' => 'https://www.siemens-healthineers.com', 'Vital Scientific / ELITech' => 'https://www.elitechgroup.com',
        'Dirui' => 'https://www.dirui.com.cn', 'Biosystems' => 'https://www.biosystems.es', 'Randox' => 'https://www.randox.com', 'Ortho Clinical Diagnostics' => 'https://www.orthoclinicaldiagnostics.com', 'Snibe' => 'https://www.snibe.com',
        'Medica' => 'https://www.medicacorp.com', 'DiaSorin' => 'https://www.diasorin.com', 'Tosoh' => 'https://www.tosohbioscience.com', 'bioMerieux' => 'https://www.biomerieux.com', 'Boditech' => 'https://www.boditech.co.kr',
        'Wondfo' => 'https://www.wondfo.com', 'Stago' => 'https://www.stago.com', 'Werfen / Instrumentation Laboratory' => 'https://www.werfen.com', 'Arkray' => 'https://www.arkray.co.jp', 'ACON' => 'https://www.aconlabs.com',
        'Bio-Rad' => 'https://www.bio-rad.com', 'Trinity Biotech' => 'https://www.trinitybiotech.com', 'Radiometer' => 'https://www.radiometer.com', 'Nova Biomedical' => 'https://www.novabiomedical.com', 'Alifax' => 'https://www.alifax.com',
        'Diesse' => 'https://www.diesse.it', 'Sarstedt' => 'https://www.sarstedt.com', 'BD' => 'https://www.bd.com', 'Cepheid' => 'https://www.cepheid.com', 'Qiagen' => 'https://www.qiagen.com', 'Thermo Fisher' => 'https://www.thermofisher.com',
        'BioTek / Agilent' => 'https://www.agilent.com', 'Tecan' => 'https://www.tecan.com', 'GE Healthcare' => 'https://www.gehealthcare.com', 'Philips' => 'https://www.philips.com/healthcare', 'Schiller' => 'https://www.schiller.ch',
        'Applied Biosystems / Thermo' => 'https://www.thermofisher.com',
    ];

    /** @return list<array{label: string, url: string, status: string}> */
    public static function for(string $vendor, string $transport, string $category): array
    {
        $links = [];
        if (isset(self::SITES[$vendor])) {
            $links[] = ['label' => $vendor.' official site (find the model, its interface / LIS manual and drivers here, or ask the local distributor)', 'url' => self::SITES[$vendor], 'status' => 'unchecked'];
        }
        if ($transport === 'serial') {
            $links[] = ['label' => 'Serial-to-TCP gateway maker (Moxa NPort), see docs/analyzers.md', 'url' => 'https://www.moxa.com', 'status' => 'unchecked'];
        }
        if ($category === 'imaging') {
            $links[] = ['label' => 'Orthanc (free DICOM server) for machines that only export DICOM', 'url' => 'https://www.orthanc-server.com', 'status' => 'unchecked'];
        }

        return array_slice($links, 0, 4);
    }
}
