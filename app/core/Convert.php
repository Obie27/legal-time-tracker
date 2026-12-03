<?php
namespace App\Core;

// Turns a Word (.docx) file into PDF with LibreOffice, so the viewer only ever deals with PDFs.
// The file is checked by its contents, converted in a throwaway folder with its own LibreOffice profile and a time limit,
// and the result must be a PDF. Needs LibreOffice on the server (SOFFICE_PATH in .env, or `soffice` on the PATH).
// Files come from many firms and may be hostile, so on a real server set CONVERT_DOCKER_IMAGE: LibreOffice then runs in a
// container with no network, a read-only file system, no capabilities, limited memory and processes, and an unprivileged user.
class Convert {
    private const TIMEOUT_SECONDS = 60;

    public static function soffice(): ?string {
        $path = Env::get('SOFFICE_PATH');
        if ($path) {
            return is_executable($path) ? $path : null;
        }
        foreach (['/opt/homebrew/bin/soffice', '/usr/local/bin/soffice', '/usr/bin/soffice', '/usr/bin/libreoffice', '/Applications/LibreOffice.app/Contents/MacOS/soffice'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    // A real .docx is a zip with word/document.xml. Names and browser-sent types are not trusted.
    public static function isDocx(string $bytes): bool {
        if (substr($bytes, 0, 2) !== 'PK') {
            return false;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        $ok = $zip->open($tmp) === true && $zip->locateName('word/document.xml') !== false;
        if ($ok) {
            $zip->close();
        }
        unlink($tmp);
        return $ok;
    }

    public static function docxToPdf(string $docx): string {
        $image = Env::get('CONVERT_DOCKER_IMAGE');
        $soffice = $image ? 'soffice' : (self::soffice() ?? throw new ApiException(400, 'Word files cannot be converted on this server (LibreOffice is not installed). Upload a PDF instead.'));
        if (!self::isDocx($docx)) {
            throw ApiException::bad('That is not a valid Word (.docx) file');
        }
        $dir = sys_get_temp_dir() . '/ltt_convert_' . Uuid::v4();
        mkdir($dir, 0700);
        try {
            file_put_contents("$dir/input.docx", $docx);
            if ($image) {
                chmod($dir, 0777); // the container runs as an unprivileged user and must write the PDF here
                $cmd = ['docker', 'run', '--rm', '--network', 'none', '--read-only', '--tmpfs', '/tmp', '--memory', '1g', '--cpus', '1', '--pids-limit', '128',
                    '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--user', '65534:65534', '-e', 'HOME=/tmp', '-v', "$dir:/work", '-w', '/work', $image,
                    'soffice', '-env:UserInstallation=file:///tmp/profile', '--headless', '--norestore', '--convert-to', 'pdf', '--outdir', '/work', '/work/input.docx'];
            } else {
                $cmd = [$soffice, '-env:UserInstallation=file://' . $dir . '/profile', '--headless', '--norestore', '--convert-to', 'pdf', '--outdir', $dir, "$dir/input.docx"];
            }
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['HOME' => $dir, 'PATH' => '/usr/bin:/bin:/opt/homebrew/bin:/usr/local/bin']);
            if (!is_resource($proc)) {
                throw new \RuntimeException('could not start LibreOffice');
            }
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $deadline = time() + self::TIMEOUT_SECONDS;
            $output = '';
            while (proc_get_status($proc)['running']) {
                if (time() > $deadline) {
                    proc_terminate($proc, 9);
                    throw new \RuntimeException('LibreOffice timed out');
                }
                $output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                usleep(100000);
            }
            proc_close($proc);
            $pdf = is_file("$dir/input.pdf") ? file_get_contents("$dir/input.pdf") : '';
            if (substr($pdf, 0, 5) !== '%PDF-') {
                throw new \RuntimeException('LibreOffice produced no PDF: ' . substr($output, 0, 300));
            }
            return $pdf;
        } catch (\RuntimeException $e) {
            // Detail goes to the server log; the user gets a plain message.
            ErrorHandler::handle($e, Env::get('LOG_FILE') ?: __DIR__ . '/../logs/app.log', false);
            throw ApiException::bad('That Word file could not be converted. Save it as a PDF and upload that instead.');
        } finally {
            self::removeDir($dir);
        }
    }

    private static function removeDir(string $dir): void {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
