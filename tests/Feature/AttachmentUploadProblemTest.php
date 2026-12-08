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
