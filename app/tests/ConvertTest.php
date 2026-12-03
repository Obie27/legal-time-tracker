<?php
namespace App\Tests;

use App\Core\Convert;
use App\Modules\Tracker\Directory;

final class ConvertTest extends DbTestCase {
    // The smallest valid .docx: a zip with three parts.
    public static function docx(string $text = 'Hello precedent'): string {
        $tmp = tempnam(sys_get_temp_dir(), 'dx');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $bytes = file_get_contents($tmp);
        unlink($tmp);
        return $bytes;
    }

    public function testIsDocxChecksContentsNotNames(): void {
        $this->assertTrue(Convert::isDocx(self::docx()));
        $this->assertFalse(Convert::isDocx('%PDF-1.4 not a word file'));
        $zipOnly = tempnam(sys_get_temp_dir(), 'z');
        $z = new \ZipArchive();
        $z->open($zipOnly, \ZipArchive::OVERWRITE);
        $z->addFromString('readme.txt', 'x');
        $z->close();
        $this->assertFalse(Convert::isDocx(file_get_contents($zipOnly)));
        unlink($zipOnly);
    }

    public function testRejectsAFakeDocx(): void {
        $this->assertApiStatus(400, fn () => Convert::docxToPdf('PK not really a zip'));
    }

    public function testConvertsAndStoresAsPdf(): void {
        if (!Convert::soffice()) {
            $this->markTestSkipped('LibreOffice is not installed');
        }
        $this->assertStringStartsWith('%PDF-', Convert::docxToPdf(self::docx()));
        $user = $this->makeUser('billing_admin');
        $doc = Directory::upload($user['id'], $this->makeMatter(), 'Engagement letter', self::docx());
        $this->assertStringStartsWith('%PDF-', Directory::fileBytes($doc['id']));
    }
}
