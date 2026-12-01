<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice;

use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderedArtifact;

final readonly class LibreOfficePdfExporter
{
    public function __construct(private RendererSandbox $sandbox) {}

    public function export(string $docx): string
    {
        $profile = file_get_contents(__DIR__.'/registrymodifications.xcu');
        if ($profile === false) {
            throw new \RuntimeException('LibreOffice profile is unavailable.');
        }

        return $this->sandbox->run(['/bin/sh', '-ec', <<<'SH'
            /usr/local/libexec/libreoffice --version | /usr/bin/awk '
                $1 == "LibreOffice" {
                    split($2, v, ".")
                    if (v[1] > 26 || (v[1] == 26 && (v[2] > 2 || (v[2] == 2 && v[3] >= 7)))) ok = 1
                }
                END { exit !ok }
            '
            mkdir -m 700 -p /tmp/lo_job/user
            cp /work/job/profile.xcu /tmp/lo_job/user/registrymodifications.xcu
            /usr/local/libexec/libreoffice -env:UserInstallation=file:///tmp/lo_job --headless --invisible --nologo                 --nodefault --norestore --convert-to                 'pdf:writer_pdf_Export:{"SelectPdfVersion":{"type":"long","value":"2"}}'                 --outdir /tmp /work/job/output.docx >&2
            exec /usr/bin/cat /tmp/output.pdf
            SH], ['profile.xcu' => $profile, 'output.docx' => $docx], RenderedArtifact::MAX_BYTES);
    }
}
