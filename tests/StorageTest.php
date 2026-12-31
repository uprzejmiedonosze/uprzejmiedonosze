<?php

namespace UprzejmieDonosze\Tests;

use PHPUnit\Framework\TestCase;
use Aws\MockHandler;
use Aws\Result;
use store\S3;

/** \storage\S3 against a mocked handler – no network. */
class StorageTest extends TestCase
{
    protected function tearDown(): void
    {
        // Undo any MockHandler override from this test. Uses harmless
        // placeholder config (not \B2_REGION etc., which may be empty in
        // this test environment and would fail S3Client construction) —
        // nothing else in this test file ever exercises this instance
        // for real, so the values themselves don't matter.
        \storage\b2(new S3('reset', 'k', 's', 'https://example.test', 'us-east-1'));
    }

    /**
     * S3::uploadPrivate() must not require an ACL (backups are private).
     * Assert it resolves against the mock handler with a known key.
     */
    public function testUploadPrivateWithoutAcl(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ud-test');
        file_put_contents($tmp, 'backup-content');
        $b2Handler = new MockHandler([new Result([])]);

        $s3 = new S3('backup-bucket', 'k', 's', 'https://example.test', 'us-east-1', ['handler' => $b2Handler]);
        $ok = $s3->uploadPrivate($tmp, 'db/store-2026-01-01-daily.sql.gz');
        unlink($tmp);

        $this->assertTrue($ok);
        $this->assertCount(0, $b2Handler);
    }

    /**
     * S3::listObjects() must return an empty array on error (not throw).
     */
    public function testListObjectsReturnsEmptyOnError(): void
    {
        $b2Handler = new MockHandler([new \Aws\Exception\AwsException('boom', new \Aws\Command('ListObjects'))]);

        $s3 = new S3('backup-bucket', 'k', 's', 'https://example.test', 'us-east-1', ['handler' => $b2Handler]);
        $this->assertSame([], $s3->listObjects('db/store-'));
    }

    /**
     * When a part fails during multipart upload, the dangling upload must be
     * aborted and the method must return false (not throw).
     */
    public function testUploadMultipartPrivateAbortsOnPartFailure(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ud-test');
        file_put_contents($tmp, str_repeat('x', 17 * 1024 * 1024));

        $handler = new MockHandler([
            new Result(['UploadId' => 'TEST-UPLOAD-ID']),                                   // CreateMultipartUpload
            new \Aws\Exception\AwsException('upload part failed', new \Aws\Command('UploadPart')), // Part 1 fails
            new Result(['ETag' => '"etag-1"']),                                             // Part 2 OK
            new Result(['ETag' => '"etag-2"']),                                             // Part 3 OK
            new Result(['ETag' => '"etag-3"']),                                             // Part 4 OK
            new Result(['ETag' => '"etag-4"']),                                             // unused
            new Result([]),                                                                 // AbortMultipartUpload
        ]);

        $s3 = new S3('backup-bucket', 'k', 's', 'https://example.test', 'us-east-1', ['handler' => $handler]);
        $ok = $s3->uploadMultipartPrivate($tmp, 'db/store-2026-01-01-daily.sql.gz.age', 5 * 1024 * 1024);

        unlink($tmp);

        $this->assertFalse($ok);
        $this->assertStringContainsString('upload part failed', (string) $s3->getLastError());
        $abortCmd = $handler->getLastCommand();
        $this->assertSame('AbortMultipartUpload', $abortCmd->getName());
        $this->assertSame('TEST-UPLOAD-ID', $abortCmd['UploadId']);
    }
}
