<?php

use App\Models\Nfe;
use App\NotaFiscal\Actions\TransmitirNfeAction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArgvInput;

if (getenv('APP_ENV') !== 'testing'
    || ! str_starts_with((string) getenv('DB_DATABASE'), sys_get_temp_dir().'/ifw-test-')
    || getenv('IFW_TEST_MARKER') !== getenv('DB_DATABASE').'.marker') {
    exit(1);
}

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('IFW_TEST_PHASE') === 'before') {
    Event::listen(JobProcessing::class, function () {
        file_put_contents(getenv('IFW_TEST_MARKER'), 'antes-do-processamento');
        sleep(30);
    });
}
$app->instance(TransmitirNfeAction::class, new class extends TransmitirNfeAction
{
    public function __construct() {}

    public function execute(Nfe $nfe): Nfe
    {
        if ((string) $nfe->id === getenv('IFW_TEST_COMPLETED_NOTE')) {
            $nfe->update(['status' => 'autorizada', 'tentativas' => $nfe->tentativas + 1]);

            return $nfe;
        }

        $nfe->update(['status' => 'transmitindo', 'tentativas' => $nfe->tentativas + 1]);
        file_put_contents(getenv('IFW_TEST_MARKER'), 'transmissao-simulada');
        sleep(30);

        return $nfe;
    }
});

exit($app->handleCommand(new ArgvInput));
