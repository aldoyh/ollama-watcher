<?php

namespace App\Commands;

use Laravel\Dusk\Browser;
use Laravel\Dusk\Chrome\ChromeProcess;
use Symfony\Component\Process\Process;
use Laravel\Dusk\Console\DuskCommand as BaseCommand;


class OllamaPullCommand extends BaseCommand
{
    protected $signature = 'ollama:pull {model?}';
    protected $description = 'Pull the latest or specified Ollama model with retry logic';
    protected static $modelToPull = null;

    public function handle()
    {
        $model = $this->getModelToPull();

        $this->browse(function (Browser $browser) use ($model) {
            $browser->visit('about:blank'); // Start with a blank page

            $maxRetries = 5;
            $retryCount = 0;
            $sleepTime = 10;

            while ($retryCount < $maxRetries) {
                $this->runOllamaPullCommand($model);

                // Check for success or error in the console output
                $output = $this->getConsoleOutput();
                if (str_contains($output, "Successfully pulled")) {
                    $this->info("Successfully pulled $model");
                    return;
                } elseif (str_contains($output, "Error")) {
                    $this->error("[" . date('Y-m-d H:i:s') . "] Error detected in output:");
                    $this->line($output);

                    $retryCount++;
                    if ($retryCount < $maxRetries) {
                        $this->info("[" . date('Y-m-d H:i:s') . "] Retrying in $sleepTime seconds...");
                        sleep($sleepTime);
                        $sleepTime *= 2; // Exponential backoff
                    }
                } else {
                    // Unexpected output, might need to adjust the checks
                    $this->error("Unexpected output from 'ollama pull' command.");
                    return;
                }
            }

            $this->error("Maximum retries ($maxRetries) reached. Exiting.");
        });
    }
    
    protected function driver()
    {
        $options = (new \Facebook\WebDriver\Chrome\ChromeOptions)->addArguments(collect([
            '--disable-gpu',
            '--headless',
            '--window-size=1920,1080',
        ])->all());

        return \Facebook\WebDriver\Remote\RemoteWebDriver::create(
            'http://localhost:9515',
            \Facebook\WebDriver\Remote\DesiredCapabilities::chrome()->setCapability(
                \Facebook\WebDriver\Chrome\ChromeOptions::CAPABILITY,
                $options
            )
        );
    }

    protected function getModelToPull()
    {
        if (static::$modelToPull === null) {
            $modelName = $this->argument('model');

            if ($modelName) {
                static::$modelToPull = $modelName;
            } else {
                $driver = $this->driver();
                $browser = new Browser($driver);
                $browser->visit('https://ollama.com/library');
                $modelName = $browser->text('body > div > div:nth-child(2) > div:nth-child(1) > div:nth-child(1) > div:nth-child(1) > a:nth-child(1) > h2:nth-child(1)');
                $browser->quit();
                if (empty($modelName)) {
                    $this->error("Could not find the latest model on the Ollama library page.");
                    exit(1);
                }
                $this->info("[" . date('Y-m-d H:i:s') . "] Latest model found: $modelName");
                static::$modelToPull = $modelName;
            }
        }

        return static::$modelToPull;
    }

    protected function runOllamaPullCommand($model)
    {
        exec("ollama pull $model > /dev/null 2>&1 &");
        sleep(5);
    }

    protected function getConsoleOutput()
    {
        $output = shell_exec("ps aux | grep 'ollama pull' | grep -v grep | awk '{print \$2}' | xargs -I{} tail -n 10 /proc/{}/fd/1 2>/dev/null");
        return $output;
    }
}
