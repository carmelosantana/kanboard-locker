<?php
namespace Kanboard\Plugin\Locker\Api;

use JsonRPC\Exception\AccessDeniedException;
use Pimple\Container;

final class Procedure
{
    public function __construct(private Container $container) {}

    public function getHouseholdItems(mixed $project_id, mixed $room = ''): array
    {
        $inventory = $this->container['lockerInventory'];
        if ($this->container['api']->getUsername() === 'jsonrpc' || !is_string($room)
            || !(is_string($project_id) || is_int($project_id))
            || !preg_match('/^[1-9][0-9]*$/D', (string)$project_id)
            || !filter_var($project_id, FILTER_VALIDATE_INT) || !$inventory->allowed((int)$project_id)) {
            throw new AccessDeniedException();
        }
        $result = [];
        foreach ($inventory->all($project_id) as $item) {
            if ($room !== '' && $room !== $item['room']) {
                continue;
            }
            $result[] = ['id'=>(int)$item['id'], 'name'=>$item['name'], 'room'=>$item['room'],
                'price'=>$item['price'], 'warranty'=>$item['warranty'], 'repairs'=>$item['repairs']];
        }
        return $result;
    }
}
