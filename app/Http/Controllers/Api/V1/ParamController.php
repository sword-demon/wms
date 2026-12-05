<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\SystemParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ParamController extends Controller
{
    use ApiHelpers;

    /**
     * 参数列表：任何登录用户可读（前端要按参数调整分页与提示），只有管理员能改。
     */
    public function index(): JsonResponse
    {
        return ApiResponse::success(['params' => SystemParams::describe()]);
    }

    /**
     * 修改单个参数。
     */
    public function update(Request $request, string $key): JsonResponse
    {
        if (! SystemParams::isValidKey($key)) {
            return ApiResponse::error('参数不存在', 404);
        }

        $before = SystemParams::get($key);
        $value = $request->validate(['value' => ['present']]);

        $param = SystemParams::set($key, $value['value']);

        $this->audit($request, 'param.update', $param, [
            'key' => $key,
            'from' => $before,
            'to' => SystemParams::get($key),
        ]);

        return ApiResponse::success(['params' => SystemParams::describe()], '参数已更新');
    }
}
