<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * The reply routes refuse a reply whose attachment would be dropped (ticket
 * #80103: "here is the updated proposal" went out with no proposal). These are
 * the checks they run before posting.
 */
class AttachmentUploadProblemTest extends TestCase
{
    private array $tmp = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->tmp);
        $_FILES = [];
    }

    private function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'att');
        file_put_contents($path, $bytes);
        return $this->tmp[] = $path;
    }

    public function test_only_bad_files_are_reported_and_php_size_refusals_are_not_silent(): void
    {
        $pdf = $this->file("%PDF-1.4\n%âãÏÓ\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $php = $this->file("<?php echo 'hi';\n");
        $_FILES['attachments'] = [
            'name'     => ['proposal.pdf', 'huge.pdf', 'too-big-for-php.pdf', 'shell.php', ''],
            'tmp_name' => [$pdf, $pdf, '', $php, ''],
            'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_OK, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE],
            'size'     => [400, UPLOAD_MAX_SIZE + 1, 0, 17, 0],
        ];

        $this->assertCount(4, postedFiles(), 'only the empty picker slot is skipped');

        $limit = formatFileSize(UPLOAD_MAX_SIZE);
        $this->assertSame([
            "File too large (max {$limit}): huge.pdf",
            "File too large (max {$limit}): too-big-for-php.pdf",
            'File type not allowed: shell.php',
        ], attachmentUploadProblems());
    }

    public function test_ini_sizes_parse_like_php(): void
    {
        $this->assertSame(69206016, iniBytes('66M'));
        $this->assertSame(8 * 1024, iniBytes('8k'));
        $this->assertSame(2 * 1024 ** 3, iniBytes(' 2G '));
        $this->assertSame(8388608, iniBytes('8388608'));
        $this->assertSame(0, iniBytes(''));
    }

    public function test_emailed_parts_skip_signature_logos_and_report_what_cannot_come_in(): void
    {
        $file = '#microsoft.graph.fileAttachment';
        [$take, $problems] = inboundAttachmentPlan([
            ['@odata.type' => $file, 'name' => 'image001.jpg', 'size' => 16868, 'isInline' => true],      // signature logo
            ['@odata.type' => $file, 'name' => 'image002.png', 'size' => 180000, 'isInline' => true],     // pasted screenshot
            ['@odata.type' => $file, 'name' => 'proposal.pdf', 'size' => 2000000, 'isInline' => false],
            ['@odata.type' => $file, 'name' => 'video.mp4', 'size' => UPLOAD_MAX_SIZE + 1, 'isInline' => false],
            ['@odata.type' => '#microsoft.graph.itemAttachment', 'name' => 'FW: invoice', 'size' => 9000, 'isInline' => false],
        ]);
        $this->assertSame(['image002.png', 'proposal.pdf'], array_column($take, 'name'));
        $this->assertSame([
            'File too large (max ' . formatFileSize(UPLOAD_MAX_SIZE) . '): video.mp4',
            "Attached emails and cloud links can't be added: FW: invoice",
        ], $problems);
    }

    public function test_a_good_upload_has_no_problems(): void
    {
        $_FILES['attachments'] = [
            'name' => ['a.pdf'], 'tmp_name' => [$this->file("%PDF-1.4\n%%EOF\n")],
            'error' => [UPLOAD_ERR_OK], 'size' => [15],
        ];
        $this->assertSame([], attachmentUploadProblems());
        $this->assertSame([], attachmentUploadProblems('no_such_field'));
    }
}
