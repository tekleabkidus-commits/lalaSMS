<?php

namespace Tests;

use Illuminate\Testing\TestResponse;

/** Behaves like the Android app: holds work it was given and reports results on the next contact. */
class FakePhone
{
    public string $token = '';

    public array $held = [];

    public array $sent = [];

    public array $results = [];

    public array $released = [];

    public array $extra = [];

    /** sub => fn($job): array{state,code?} */
    public array $behaviour = [];

    public function __construct(private TestCase $t, public string $install, public array $sims) {}

    public function connect(string $user, string $pass): TestResponse
    {
        $r = $this->t->postJson('/api/phone/connect', ['username' => $user, 'password' => $pass, 'install' => str_pad($this->install, 20, 'x'), 'model' => 'Phone '.$this->install]);
        $this->token = $r->json('token') ?? '';

        return $r;
    }

    public function sync(): TestResponse
    {
        $body = $this->extra + ['version' => '1', 'battery' => 80, 'charging' => true, 'local_pause' => false, 'default_app' => true, 'results' => $this->results, 'released' => $this->released,
            'sims' => array_map(fn ($sub, $net) => ['sub' => $sub, 'slot' => $sub - 1, 'operator' => $net === 'ethio' ? 'Ethio telecom' : 'Safaricom', 'mccmnc' => $net === 'ethio' ? '63601' : '63602', 'ready' => true, 'signal' => 3], array_keys($this->sims), $this->sims)];
        $r = $this->t->withToken($this->token)->postJson('/api/phone/sync', $body);
        if ($r->status() === 200) {
            $this->results = $this->released = [];
            array_push($this->held, ...$r->json('jobs'));
        }

        return $r;
    }

    /** Send everything held. */
    public function work(): int
    {
        $n = 0;
        foreach ($this->held as $job) {
            $result = isset($this->behaviour[$job['sub']]) ? $this->behaviour[$job['sub']]($job) : ['state' => 'sent', 'code' => -1];
            $this->results[] = ['id' => $job['id'], 'lease' => $job['lease']] + $result;
            if ($result['state'] === 'sent') {
                $this->sent[] = $job['to'];
            }
            $n++;
        }
        $this->held = [];

        return $n;
    }
}
