<?php


namespace happy\admin\libs\command;

use think\console\Command;
use think\Exception;

class AdminEntranceRename extends Command
{
    protected function configure(): void
    {
        // 设置命令名称、描述和帮助信息
        $this->setName('admin:entrance')
            ->setDescription('重命名管理入口文件名')
            ->setHelp('该命令用于重命名位于public目录下的管理入口文件。默认文件名为admin.php。');
    }
    
    /**
     * @param \think\console\Input $input
     * @param \think\console\Output $output
     * @return void
     * @throws Exception
     */
    protected function execute(\think\console\Input $input, \think\console\Output $output): void
    {
        if (!$this->app->config->get('happy.installed', false)) {
            $output->writeln("系统未安装，请先安装系统后再执行此命令。");
            return;
        }
        // 获取配置文件中的管理入口文件名，默认为 'admin.php'
        $newFileName = $this->app->config->get('happy.admin_entrance', 'admin.php');
        $publicPath = $this->app->getRootPath() . 'public' . DIRECTORY_SEPARATOR;
        
        // 默认文件路径
        $defaultFilePath = $publicPath . 'admin.php';

        if ($newFileName === 'admin.php') {
            $output->writeln("目标文件名与默认文件名相同，无需处理。");
            return;
        }

        $newFilePath = $publicPath . $newFileName;

        // 幂等处理：源入口不存在时，若目标入口已在，说明之前已重命名过，直接跳过。
        // 不能在未确认源文件的情况下先删除目标文件，否则重复执行会把唯一的入口删掉。
        if (!file_exists($defaultFilePath)) {
            if (file_exists($newFilePath)) {
                $output->writeln("管理入口已重命名为：{$newFileName}，无需重复处理。");
                return;
            }
            $output->writeln("<comment>警告：管理入口文件不存在：{$defaultFilePath}</comment>");
            $output->writeln("请确认 public/admin.php 已部署（可运行 composer reinstall mowzs/happy-admin-system 恢复）。");
            return;
        }

        // 源入口存在，才删除旧的目标文件
        if (file_exists($newFilePath)) {
            if (!unlink($newFilePath)) {
                $output->writeln("请检查文件权限：{$newFilePath}");
                $output->writeln('文件删除失败');
                throw new Exception("无法删除已存在的文件：{$newFilePath}");
            }
            $output->writeln("已删除旧的目标文件：{$newFilePath}");
        }

        // 重命名默认文件到新的文件名
        if (!rename($defaultFilePath, $newFilePath)) {
            throw new Exception("无法重命名文件从 {$defaultFilePath} 到 {$newFilePath}");
        }

        $output->writeln("成功将管理入口文件重命名为：{$newFileName}");
    }
}
