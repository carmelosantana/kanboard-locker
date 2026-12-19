<?php
namespace Kanboard\Plugin\Locker;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Locker\Api\Procedure;
use Kanboard\Plugin\Locker\Model\Inventory;
use Kanboard\Plugin\Locker\Model\McpTools;

class Plugin extends Base
{
    public function initialize()
    {
        $this->container['lockerInventory'] = static fn ($c) => new Inventory($c);
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new Procedure($this->container));
        }
        if (!isset($this->container['hook'])) {
            return;
        }
        $this->hook->on('kit:apps', fn () => [[
            'id' => 'locker.inventory', 'label' => t('Locker'), 'icon' => 'archive',
            'keywords' => ["inventory", "household", "rooms", "repairs", "receipts", "warranties"],
            'route' => ['LockerController', 'index', 'plugin' => 'Locker'],
            'can' => fn (array $user): bool => $this->helper->user->hasAccess('LockerController', 'index'),
        ]]);
        $this->hook->on("template:header:dropdown", ["template"=>"Locker:locker/link"]);
        $this->hook->on("template:project-header:view-switcher", ["template"=>"Locker:locker/tab"]);
        $this->hook->on("template:layout:css", ["template"=>"plugins/Locker/Assets/css/locker.css"]);
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Locker'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'),true)['version']; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginDescription() { return t('Track household belongings, warranties, receipts and repairs by room.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-locker'; }
    public function getPluginLicense() { return 'MIT'; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
}
