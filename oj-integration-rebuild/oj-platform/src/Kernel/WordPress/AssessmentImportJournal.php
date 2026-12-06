<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\WordPress;

use CodingPanda\OjPlatform\Shared\Assessment\ImportWrites;
use RuntimeException;

/** The receipt lives in the application transaction. The authenticated write-ahead log survives its rollback. */
final class AssessmentImportJournal
{
    private $lock;
    private $stream = null;
    private string $path;
    private ?string $attempt = null;

    public static function open(string $key): self
    {
        $uploads = wp_upload_dir(null, false);
        if (!empty($uploads['error']) || empty($uploads['basedir'])) { throw new RuntimeException('Assessment journal storage unavailable.'); }
        global $wpdb;
        $site = substr(hash('sha256',$wpdb->options),0,16);
        return new self($uploads['basedir'].'/.oj-assessment-recovery-'.$site, $key, wp_salt('auth'));
    }

    public function __construct(string $directory, private readonly string $key, private readonly string $secret)
    {
        if (!preg_match('/^oj_share_receipt_([0-9a-f]{64})$/D', $key, $match)) { throw new RuntimeException('Invalid assessment receipt.'); }
        if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) { throw new RuntimeException('Assessment journal directory unavailable.'); }
        if (is_link($directory)) { throw new RuntimeException('Invalid assessment journal directory.'); }
        // Bounded permanent lock stripes avoid unlink/reopen races between imports, expiry and WP-Cron.
        $this->lock = fopen($directory.'/lock-'.$match[1][0].'.php','c+b');
        if (!$this->lock || !flock($this->lock,LOCK_EX | LOCK_NB)) { throw new RuntimeException('Assessment recovery is busy. Retry the upload.'); }
        $this->path = $directory.'/'.$match[1].'.php';
    }

    public function start(string $digest): string
    {
        $this->stream = fopen($this->path,'x+b');
        if (!$this->stream) { throw new RuntimeException('Assessment recovery is pending.'); }
        $this->attempt = bin2hex(random_bytes(16));
        if (DIRECTORY_SEPARATOR === '/') {
            $directory = fopen(dirname($this->path),'rb');
            if (!$directory) { throw new RuntimeException('Assessment recovery directory unavailable.'); }
            try { if (!fsync($directory)) { throw new RuntimeException('Could not persist the recovery journal path.'); } }
            finally { fclose($directory); }
        }
        $this->write("<?php exit; __halt_compiler();\n");
        $this->append(['type'=>'start','attempt'=>$this->attempt,'digest'=>$digest]);
        return $this->attempt;
    }

    public function append(array $entry): void
    {
        if (!$this->stream) { throw new RuntimeException('Assessment journal is not open.'); }
        // Encrypted at rest even on upload servers which serve PHP as static data.
        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt(json_encode($entry,JSON_THROW_ON_ERROR),'aes-256-ctr',
            hash_hmac('sha256','encrypt|'.$this->key,$this->secret,true),OPENSSL_RAW_DATA,$iv);
        if ($ciphertext === false) { throw new RuntimeException('Could not protect assessment recovery metadata.'); }
        $encoded = base64_encode($iv.$ciphertext);
        $this->write(hash_hmac('sha256',$this->key.'|'.$encoded,$this->secret).' '.$encoded."\n");
    }

    /** A truncated last write never authorized an effect: append() must fsync before returning. */
    public function recover(callable $readReceipt): void
    {
        $this->closeStream();
        if (!file_exists($this->path)) { return; }
        if (is_link($this->path)) { throw new RuntimeException('Invalid assessment journal file.'); }
        $stream = fopen($this->path,'rb');
        if (!$stream) { throw new RuntimeException('Assessment recovery log unavailable.'); }
        $entries = [];
        try {
            $header = fgets($stream);
            if ($header !== false && str_ends_with($header,"\n") && $header !== "<?php exit; __halt_compiler();\n") {
                throw new RuntimeException('Invalid assessment recovery log.');
            }
            while (($line = fgets($stream)) !== false) {
                if (!str_ends_with($line,"\n")) { break; }
                [$signature,$encoded] = array_pad(explode(' ',rtrim($line,"\r\n"),2),2,'');
                if (!hash_equals(hash_hmac('sha256',$this->key.'|'.$encoded,$this->secret),$signature)) {
                    throw new RuntimeException('Assessment recovery log authentication failed.');
                }
                $message = base64_decode($encoded,true);
                if ($message === false || strlen($message)<17) { throw new RuntimeException('Invalid recovery metadata.'); }
                $json = openssl_decrypt(substr($message,16),'aes-256-ctr',
                    hash_hmac('sha256','encrypt|'.$this->key,$this->secret,true),OPENSSL_RAW_DATA,substr($message,0,16));
                if ($json===false) { throw new RuntimeException('Could not read assessment recovery metadata.'); }
                $entries[] = json_decode($json,true,flags:JSON_THROW_ON_ERROR);
            }
            if (!feof($stream)) { throw new RuntimeException('Incomplete assessment recovery log read.'); }
        } finally { fclose($stream); }
        if ($entries !== []) {
            $start = array_shift($entries);
            if (($start['type'] ?? '') !== 'start') { throw new RuntimeException('Missing assessment import identity.'); }
            $receipt = $readReceipt($this->key);
            $committed = $receipt !== null;
            if ($committed && (($receipt['attempt'] ?? '') !== $start['attempt'] || ($receipt['digest'] ?? '') !== $start['digest'])) {
                throw new RuntimeException('Assessment receipt belongs to a different import. Manual review required.');
            }
            foreach (array_reverse($entries) as $entry) { ImportWrites::reconcile($entry,$committed); }
        }
        if (!unlink($this->path)) { throw new RuntimeException('Could not close assessment recovery log.'); }
    }

    private function write(string $bytes): void
    {
        if (fwrite($this->stream,$bytes) !== strlen($bytes) || !fflush($this->stream) || !fsync($this->stream)) {
            throw new RuntimeException('Assessment recovery record could not be persisted.');
        }
    }

    private function closeStream(): void
    {
        if ($this->stream) { fclose($this->stream); $this->stream = null; }
    }

    public function close(): void
    {
        $this->closeStream();
        if ($this->lock) { flock($this->lock,LOCK_UN); fclose($this->lock); $this->lock = null; }
    }

    public function __destruct() { $this->close(); }
}
