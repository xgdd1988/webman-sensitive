# webman-sensitive
Webman 敏感词检测，过滤，标记

<p>
    <a href="https://packagist.org/packages/xgdd1988/webman-sensitive"><img src="https://img.shields.io/badge/php->=8.0-8892BF.svg" alt="Minimum PHP Version"></a>
    <a href="https://packagist.org/packages/xgdd1988/webman-sensitive"><img src="https://img.shields.io/badge/webman->=1.4.x-8892BF.svg" alt="Minimum Webman Version"></a>
    <a href="https://packagist.org/packages/xgdd1988/webman-sensitive"><img src="https://poser.pugx.org/xgdd1988/webman-sensitive/v/stable" alt="Stable Version"></a>
    <a href="https://packagist.org/packages/xgdd1988/webman-sensitive"><img src="https://poser.pugx.org/xgdd1988/webman-sensitive/downloads" alt="Total Downloads"></a>
    <a href="https://packagist.org/packages/xgdd1988/webman-sensitive"><img src="https://poser.pugx.org/xgdd1988/webman-sensitive/license" alt="License"></a>
</p>

## 安装

```shell
composer require xgdd1988/webman-sensitive
```

## 新增：二进制 DFA 词库（低内存模式）

原实现用 `HashMap` 对象树存储词库，每个词树节点各持有一个 PHP 数组。以 39938 条 / 686 KB 的词库为例，会产生约 123023 个节点、常驻约 **60 MB/进程**；在 Webman/Workerman 多 worker 模式下，每个 worker 都会各自构建一份，内存随进程数线性放大。

本包新增 CSR 格式的紧凑二进制 DFA 词库，运行时只读查表，不再构建 PHP 对象树：

- 词库编译产物约 **1.20 MB**（123023 状态 / 123022 转移 / 3597 字符）
- 单进程常驻内存约 **4 MB**（对比原 60 MB，降约 95%），构造耗时 0.71 s → 0.003 s
- `is` / `check` / `get` / `replace` / `mark` 检测结果与原实现一致，对外 API 不变
- 请先卸载原包，然后在安装本包，使用方法不变。
- 不要在运行期动态加词：sensitive_add() / sensitive_remove() / sensitive_custom() / setFile() 会退回原内存词树，单进程内存回升到约 60 MB。要改词就改 SensitiveWord.txt 后自动重编译。

## 配置
```php
return [
    'enable'  => true,

    // 支持file，array，也可以指向自己敏感词库文件路径
    // file模式时，敏感词库位于webman根目录的config/plugin/isszz/webman-sensitive/SensitiveWord.txt，也可以指向自定义的词库文件路径
    'mode' => 'file',

    'config' => [
        'repeat' => true, // 重复替换为敏感词相同长度的字符
        'replace_char' => '*', // 替换字符
        // 标记敏感词，标签生成<mark>敏感词</mark>
        'mark' => 'mark', 
    ],

    // 干扰因子
    'interference_factors' => [
        ' ', '&', '*', '/', '|', '@', '.', '^', '~', '$',
    ],

    // 数组模式敏感词
    'sensitive_words' => [
        '工口',
        '里番',
        '性感美女',
    ],

    // 可选：二进制 DFA 词库产物路径，默认 runtime/sensitive/SensitiveWord.dfa
    // 'dfa_file' => runtime_path('sensitive/Custom.dfa'),
];

```

## 使用

facade方式
```php
use isszz\sensitive\facade\Sensitive;

class Index
{
    public function add()
    {
        // 设置干扰因子
        Sensitive::interferenceFactor(['(', ')', ',', '，', ';', '；', '。']);

        // 添加一个额外的敏感词，words参数支持单敏感词，多词也可以用|分割，或者直接传入多个敏感词数组
        // words = 性感美女|分隔符
        // words = ['性感美女', '数组']
        Sensitive::add(words: '性感美女');

        // 删除的敏感词，words参数同添加的格式一样
        // 第二个参数once为true时，只针对当次: is，replace，mark，操作生效
        Sensitive::remove(words: '性感美女', once: true);

        // 检测
        if (Sensitive::is(content: '检测语句')) {
            return json(['code' => 1, 'msg' => '输入内容包含敏感词，请注意用词。']);
        }

        // 替换
        $replaced = Sensitive::add(words: '垃圾')->replace(content: '替换语句垃圾要被替换', replaceChar: '*', repeat: false);

        // 标记敏感词
        $marked = Sensitive::add(words: '尼玛')->mark(content: '标记的内容，这里尼玛要被标记', tag: 'bad');

        // 提取内容中的所有敏感词
        $badWords = Sensitive::add('狗逼')->get('提取内容中的所有敏感词，狗逼，还有SB都会被提取');

        // 自定义敏感词库
        // 文件方式
        Sensitive::custom('/config/SensitiveWord.txt')
            ->is('检测尼玛的语句');

        // 数组方式
        Sensitive::custom([
            '垃圾', '尼玛', 
            //...
        ])->is('检测尼玛的语句');

        // 文件词库模式，可以添加新敏感词到词库文件
        // data参数可以是一个数组也可以是用|分割敏感词的字符串
        // append参数为true是追加模式，false时先提取词库，再去重，然后合并写入
        $sensitive->addWordToFile(data: '狗逼|傻缺', append: false);
    }
}

```
依赖注入方式
```php
use isszz\sensitive\Sensitive;

class Index
{
    public function add(Sensitive $sensitive)
    {
        // 设置干扰因子
        $sensitive->interferenceFactor(['(', ')', ',', '，', ';', '；', '。']);
        // ...
    }
}
```
助手函数方式
```php
class Index
{
    public function add(Sensitive $sensitive)
    {
        // 设置干扰因子，后返回的Sensitive实例可使用：is，replace，mark
        sensitive_interference_factor(['(', ')', ',', '，', ';', '；', '。'])
            ->is('检测语句尼玛');

        // 添加敏感词，后返回的Sensitive实例可使用：is，replace，mark
        sensitive_add(words: '性感美女')
            ->mark('你是一个性感美女，你说是不是？');

        // 移除敏感词，后返回的Sensitive实例可使用：is，replace，mark
        // 第二个参数once为true时，只针对当次: is，replace，mark，操作生效
        sensitive_remove(words: '工口', once: true)
            ->mark('你这个SB是不是想看工口类的动漫？哈哈！');

        // 检测敏感词
        if (sensitive_is('检测语句尼玛')) {
            return json(['code' => 1, 'msg' => '输入内容包含敏感词，请注意用词。']);
        }

        // replaceChar是用来设置要被替换的敏感词
        // repeat为true时根据检测出的敏感词长度设置replaceChar
        $replaced = sensitive_replace(content: '替换语句垃圾要被替换', replaceChar: '*', repeat: true);
        // tag参数是用来设置包裹敏感词的标签名例如: 这里<bad>SB</bad>要被标记
        $marked = sensitive_mark(content: '标记的内容，这里SB要被标记', tag: 'bad');

        // 提取内容中的所有敏感词
        $badWords = sensitive_get('谁是SB，谁是狗逼，谁是傻缺');

        // 自定义敏感词库
        // 文件方式
        sensitive_custom('/config/SensitiveWord.txt')
            ->is('检测尼玛的语句');

        // 数组方式
        sensitive_custom([
            '垃圾', '尼玛', 
            //...
        ])->is('检测尼玛的语句');

        // 文件词库模式，可以添加新敏感词到词库文件
        // data参数可以是一个数组也可以是用|分割敏感词的字符串
        // append参数为true是追加模式，false时先提取词库，再去重，然后合并写入
        sensitive_add_word_to_file(data: '狗逼|傻缺', append: false);

    }
}
```



### 自动重建与并发保护

无需手动编译：首次实例化时若 `.dfa` 产物缺失，或词库文件 `mtime` 更新，会自动重建。

- 编译在**短命 PHP 子进程**中执行（`exec` + `bin/compile.php --quiet`），编译期临时数组随子进程退出释放，常驻 worker 不会出现约 60 MB 的首次编译内存抖动；`exec` 被禁用时自动回退到进程内编译。
- 使用 `flock` 排他锁（`.dfa.lock`）+ 锁内二次检查 + 带 PID 临时文件原子替换，多进程并发启动时只编译一次，不会读到半截产物。
- 编译失败只记录 `error_log` 并回退到原文本模式，不会导致 worker 启动失败。
- 词库文件不存在时，`Bootstrap` 也会在 `flock` 保护下先复制包内默认词库，再实例化 `Sensitive`，避免并发复制与首次启动异常。

### 手动编译

部署阶段可预先生成产物，避免首次请求承担编译开销：

```shell
cd /webman
php vendor/isszz/webman-sensitive/bin/compile.php
# 也可指定词库与输出路径，--quiet 静默输出
php vendor/isszz/webman-sensitive/bin/compile.php path/to/SensitiveWord.txt path/to/out.dfa --quiet
```

默认读取词库 `config/plugin/isszz/webman-sensitive/SensitiveWord.txt`，产物写入 `runtime/sensitive/SensitiveWord.dfa`；可通过配置项 `dfa_file` 修改产物路径。

### 兼容性说明

- 直接修改词库文件后，下次实例化会自动重编译；也可手动执行上面的编译命令立即生效。
- 调用 `add()` / `remove()` / `setFile()` / `setTree()` 等动态改词接口时，会自动退回原内存词树（恢复约 60 MB/进程的开销）。生产环境建议修改词库文件后重编译，避免走回退路径。
- `mode => 'array'` 或无词库文件时跳过 DFA 编译。