<?php

namespace Database\Seeders;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class ExperimentSeeder extends Seeder
{
    public const AGENT_COUNT = 1000;

    public const CUSTOMER_COUNT = 100;

    public const ADDRESSES_PER_CUSTOMER = 3;

    public const BRANCH_COUNT = 100;

    public const BRANCH_LAT = 30.0444;

    public const BRANCH_LON = 31.2357;

    /**
     * Seed the data required by the experiment and write the fixture file.
     */
    public function run(): void
    {
        $fixturePath = storage_path('app/experiment/fixtures.json');
        File::ensureDirectoryExists(dirname($fixturePath));

        $fixture = DB::transaction(function (): array {
            $this->clearExperimentData();

            $branches = $this->seedBranches();

            $runner = User::factory()->create([
                'name' => 'Experiment Runner',
                'email' => 'experiment-runner@dms.test',
            ]);

            $targets = $this->seedCustomers($branches);

            $agents = $this->seedAgents();

            return [
                'generated_at' => now()->toIso8601String(),
                'runner_token' => $runner->createToken('experiment-runner')->plainTextToken,
                'branch_ids' => array_map(static fn (Branch $branch): string => $branch->id, $branches),
                'delivery_targets' => $targets,
                'agents' => $agents,
            ];
        });

        File::put(
            $fixturePath,
            json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
        );

        $this->command?->info(sprintf(
            'Seeded %d agents, %d customers (%d addresses), %d branches. Fixture: %s',
            self::AGENT_COUNT,
            self::CUSTOMER_COUNT,
            self::CUSTOMER_COUNT * self::ADDRESSES_PER_CUSTOMER,
            self::BRANCH_COUNT,
            $fixturePath,
        ));
    }

    /**
     * @return array<int, Branch>
     */
    private function seedBranches(): array
    {
        $branches = [];

        for ($branchIndex = 1; $branchIndex <= self::BRANCH_COUNT; $branchIndex++) {
            $row = intdiv($branchIndex - 1, 10);
            $column = ($branchIndex - 1) % 10;

            $branches[] = Branch::factory()->create([
                'name' => "Experiment Branch {$branchIndex}",
                'lat' => self::BRANCH_LAT + ($row - 4.5) * 0.02,
                'lon' => self::BRANCH_LON + ($column - 4.5) * 0.02,
            ]);
        }

        return $branches;
    }

    /**
     * @param  array<int, Branch>  $branches
     * @return array<int, array{customer_id: string, customer_address_id: string, branch_id: string}>
     */
    private function seedCustomers(array $branches): array
    {
        $targets = [];

        for ($customerIndex = 1; $customerIndex <= self::CUSTOMER_COUNT; $customerIndex++) {
            $branch = $branches[($customerIndex - 1) % self::BRANCH_COUNT];

            $customer = Customer::factory()->create([
                'name' => "Experiment Customer {$customerIndex}",
            ]);

            for ($addressIndex = 1; $addressIndex <= self::ADDRESSES_PER_CUSTOMER; $addressIndex++) {
                $angle = (($customerIndex * self::ADDRESSES_PER_CUSTOMER + $addressIndex) % 360) * M_PI / 180;
                $radius = 0.003 + (($customerIndex % 5) / 1000);

                $address = CustomerAddress::factory()->for($customer)->create([
                    'name' => "Address {$addressIndex}",
                    'lat' => $branch->lat + cos($angle) * $radius,
                    'long' => $branch->lon + sin($angle) * $radius,
                    'description' => "Experiment customer {$customerIndex} address {$addressIndex}",
                ]);

                $targets[] = [
                    'customer_id' => $customer->id,
                    'customer_address_id' => $address->id,
                    'branch_id' => $branch->id,
                ];
            }
        }

        return $targets;
    }

    /**
     * @return array<int, array{id: string, email: string, token: string}>
     */
    private function seedAgents(): array
    {
        $agents = [];

        for ($agentIndex = 1; $agentIndex <= self::AGENT_COUNT; $agentIndex++) {
            $user = User::factory()->create([
                'name' => "Agent {$agentIndex}",
                'email' => "agent+{$agentIndex}@dms.test",
            ]);

            $angle = ($agentIndex / self::AGENT_COUNT) * 2 * M_PI;
            $radius = 0.005 + (($agentIndex % 100) / 100) * 0.15;

            $agent = Agent::factory()->create([
                'user_id' => $user->id,
                'name' => "Agent {$agentIndex}",
                'phone' => sprintf('+2010%08d', $agentIndex),
                'lat' => self::BRANCH_LAT + cos($angle) * $radius,
                'lon' => self::BRANCH_LON + sin($angle) * $radius,
                'status' => AgentStatus::ClockedOut->name,
                'location_last_updated_at' => now(),
            ]);

            $agents[] = [
                'id' => $agent->id,
                'email' => $user->email,
                'token' => $user->createToken('experiment-agent')->plainTextToken,
            ];
        }

        return $agents;
    }

    private function clearExperimentData(): void
    {
        DB::table('deliveries')->delete();
        DB::table('customer_addresses')->delete();
        DB::table('customers')->delete();
        DB::table('branches')->delete();
        DB::table('agents')->delete();
        DB::table('personal_access_tokens')->delete();
        DB::table('users')->where('email', 'like', 'agent+%@dms.test')->delete();
        DB::table('users')->where('email', 'experiment-runner@dms.test')->delete();
    }
}
