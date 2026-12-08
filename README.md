# H3 Studio

A PHP and MySQL control panel for local AI media workflows. It manages administrator access, workflow templates, task submission and history, media uploads, download pages, voice/post-processing jobs, and a configurable ComfyUI connection.
> **本地模型，一句话开拍，手机随时跟进。** 本项目展示的图片和视频均由运行在 Linux 服务器上的本地 AI 模型生成或处理；手机可以随时提交指令、查看进度并调整任务，半夜也能继续跟进，全程不需要 Windows 参与。上传自己拥有或获授权的场景素材后，可通过已配置的兼容本地工作流尝试根据提示词调整或替换主角；实际效果取决于本机模型和工作流。
>
> 欢迎大家下载展示站上的作品，后续会持续更新更多新鲜有趣的内容。展示服务器位于美国西海岸，访问和下载速度可能一般。


## Privacy of this release

This release contains application source, generic configuration examples, built-in workflow definitions, and the complete sanitized database schema. It contains **no production database rows**. Administrator accounts, prompts, task/event history, media metadata, file paths, access records, and uploaded or generated files are not included.

No third-party API keys or tokens are included. Keep all credentials in deployment environment files outside version control. The `.env.example` file contains only non-secret settings and generic path placeholders.

## Requirements

- PHP 7.4 or newer with PDO MySQL, Fileinfo, JSON, and session support
- MySQL 5.7 or newer (MariaDB compatible)
- Nginx or Apache with the document root set to `public/`
- ComfyUI for workflow execution
- Optional: the separate H3 scheduler, FFmpeg, TTS service, and MuseTalk installation for their respective features

## Install

1. Clone the source and set the web server document root to `public/`. Keep deployment-only configuration and `storage/` outside the served document root; the tracked `config/` files contain application logic and safe defaults.
2. Create a private deployment environment file from `.env.example`; set your own database credentials, application secret, and local service paths. Do not commit this file.
3. Create the empty database and install the sanitized schema:

   ```sh
   mysql < database/schema.sql
   ```

   The script creates an empty `h3studio_demo` database. Change its name in the SQL and deployment environment if needed.
4. Create runtime storage directories and grant access only to the PHP service account:

   ```sh
   mkdir -p storage/{logs,uploads,output,comfy-output,comfy-input,scenes}
   chmod 700 storage
   ```

5. Create the first administrator interactively:

   ```sh
   php bin/create-admin.php
   ```

6. Configure ComfyUI and any optional services through the deployment environment. The workflow definitions in `database/workflows/` are generic starter workflows; model files and custom nodes must be installed separately.
7. Serve the site over HTTPS when accessed beyond a trusted local network.

## Database

`database/schema.sql` contains the current table definitions extracted from the running application and omits all live rows and auto-increment counters. It also includes the optional shot-dubbing table. Built-in workflow definitions are stored as generic JSON files and inserted by the application when needed. Create administrator accounts with the CLI; no account or password hash is seeded.

## Data and integrations

The runtime database stores prompts, task results, event details, media metadata, output paths, and administrator password hashes. Treat database backups as private. Uploaded media, generated outputs, logs, and PHP sessions are runtime data and are ignored by Git.

Optional integrations are configured by the operator in the deployment environment. Never put GPT, OpenRouter, Claude, or other provider keys in source files, workflow exports, SQL dumps, or Git history.


## 奶蛙角色参考图

以下图片随首版一并发布，点击图片可查看原图。

### 222.png

![奶蛙参考图 222.png](assets/milkfrog/222.png)

### 333.png

![奶蛙参考图 333.png](assets/milkfrog/333.png)

### 444.png

![奶蛙参考图 444.png](assets/milkfrog/444.png)

### 555.png

![奶蛙参考图 555.png](assets/milkfrog/555.png)

## 手机端成果页示例

下面的手机截图展示了在浏览器中查看已生成奶蛙样片的方式。

![手机浏览器中的 H3 Studio 成果页](assets/milkfrog/15678.jpg)

## 奶蛙杨式 24 式展示

24 式 GIF 动作图库已整理在[独立图库页](assets/milkfrog/yang24/README.md)。GIF 也已发布在 [MilkFrogs 展示站](https://www.milkfrogs.com/index.php?page=library&type=gif&lang=en)，这里不重复上传到展示站。

06 左右倒卷肱的本地生成 MP4 样片：[在线播放或下载](assets/milkfrog/yang24-06-repulse-monkey-revision03.mp4)。

### Drunken Master 视频播放器

[▶ 在 MilkFrogs 展示页直接播放《Kung Fu Milk Frog: Drunken Master》](https://www.milkfrogs.com/showcase/drunken-master/) · [下载 GitHub MP4](assets/milkfrog/KungFuMilkFrog_DrunkenMaster_20261207.mp4)

## 持续命令会话：TMUX 与手机语音输入

除网页工作台外，运维人员也可以通过 SSH 在 Linux 服务器的 TMUX 会话里持续执行命令或与命令行助手交互。手机 SSH 客户端断开网络后，TMUX 会话仍留在服务器上；稍后重新连接并进入同一会话，就能继续查看输出和输入后续指令。

```sh
# 首次创建一个命名会话
tmux new -s h3studio

# SSH 重新连接后，继续进入原会话
tmux attach -t h3studio

# 离开会话但让会话和其中的程序继续运行：按 Ctrl-b，再按 d
```

手机端可以用 SSH 客户端连接服务器，在终端里继续发命令；需要语音输入时，可使用手机键盘自带的语音听写，把说出的指令转成文字发送。TMUX 提供的是终端会话保持能力，SSH 账号权限、命令行助手及其模型连接需要在服务器上另行配置；这不是 H3 Studio 网页内置的语音控制。TMUX 会话能跨 SSH 断线保持，但服务器重启后需要重新启动会话和任务。

No open-source license has been selected for this repository yet.

## 系统如何工作

H3 Studio 是一个运行在 Linux 服务器上的网页控制台。手机、平板或电脑只需要浏览器；控制台负责接收任务、保存参数和素材、排队并展示进度与结果。实际推理由内网 GPU 上的 ComfyUI 工作流完成，数据库保存任务状态和素材索引，生成文件保存在服务器的存储目录。

```mermaid
flowchart LR
    Phone[手机浏览器\niOS / Android] -->|HTTPS| DNS[Cloudflare DNS\nDDNS 更新公网 IPv4]
    DNS --> NAT[路由器 IPv4 NAT\n仅转发 Web 入口]
    NAT --> WEB[Linux H3 Studio\nPHP 网页与 API]
    WEB --> DB[(MySQL\n任务、配置、素材索引)]
    WEB --> GPU[内网 ComfyUI\nGPU 推理与生成]
    GPU --> FILES[(服务器文件存储\n输入素材与生成结果)]
    WEB --> FILES
    Phone <-->|进度、预览、下载| WEB
```

Cloudflare 在此架构中提供域名 DNS 解析；DDNS 客户端检测公网 IPv4 变化并更新 DNS 记录。入站连接由路由器 NAT 转发到 Linux 服务器上的 HTTPS Web 服务。ComfyUI、MySQL 和管理端口留在内网，由 H3 Studio 在服务器侧调用。域名记录、路由器转发和 HTTPS 证书需由部署环境配置；此仓库不包含 Cloudflare 凭据或 DDNS 客户端密钥。

### 一次任务的处理过程

1. 管理员用手机浏览器登录 H3 Studio，选择视频、文生图或图生图工作流，填写提示词和生成参数。
2. 可上传图片作为图像或视频工作流的参考素材。H3 Studio 校验并保存素材，在数据库记录任务、所选工作流和状态。
3. 网页服务把工作流任务提交给内网 ComfyUI；ComfyUI 调度本机模型与 GPU 执行推理。
4. H3 Studio 轮询/同步任务状态与进度，手机页面可查看排队、运行、完成或失败状态。
5. 生成文件保存在服务器。管理员可在手机上预览、播放和下载图片、GIF、视频等成果；无需登录 Windows 桌面或使用 Windows 客户端。

## 当前版本能做什么

- 手机浏览器管理：登录、提交任务、看进度、查看任务历史、预览和下载成果；页面针对窄屏布局。
- 视频生成：通过已配置的 ComfyUI API 工作流提交 MiniMax H3 文生视频或图生视频任务，设置提示词、负向提示词、时长、Seed、画面规格和导演参数。
- 图片生成：支持已配置的 Z-Image Turbo 文生图、图生图工作流。具体能力取决于服务器安装的模型、ComfyUI 节点和工作流。
- 素材管理：上传并管理图片、视频、音频、文档和压缩文件；图片可用于支持图片输入的图生图/图生视频工作流。已生成媒体可在成果页预览、播放和下载。
- 任务与成果追踪：保存任务状态、提示词、工作流快照和事件记录；展示运行进度，并整理生成结果。
- 可选后处理：代码中包含 CCTV OSD 后期处理、配音/语音生成等工作进程；需要另行安装 FFmpeg、TTS/MuseTalk 等依赖并完成服务配置。
- 可选自动队列：`public/v2queue.php` 对接独立的 H3 scheduler。调度器代码和运行配置不包含在本首版目录中。

**关于把视频交给大模型：**首版提供视频上传和素材管理，也能把图片传入有对应输入节点的生成工作流。通用视频理解、自动摘要或将任意视频直接作为 GPT、Claude 等多模态模型输入，需要另外接入并配置兼容的模型/API；当前源码没有内置这类通用分析调用，也不包含任何厂商 API key。图片/视频的上传保存与“模型已能理解该格式”是两回事，需按所选工作流或模型确认。

## 手机远程访问与网络要求

- 服务器运行 Linux、PHP、MySQL、ComfyUI 和所需模型；有公网 IPv4 的路由器通过 NAT 把 HTTPS Web 入口转发到服务器。
- Cloudflare DNS 使用 DDNS 随公网 IPv4 变化更新域名记录，手机通过域名和 HTTPS 访问网页。
- 手机端仅需现代浏览器和网络连接；任务提交、查看进度、预览和下载通过网页完成，不依赖 Windows 客户端、Windows 文件共享或远程桌面。
- GPU 推理仍在服务器本机执行，因此服务器、ComfyUI、模型和网络必须在线。手机可远程操作，不代表手机本身执行模型推理。
- 只把 Web 入口经 HTTPS 对外提供；MySQL、ComfyUI 和其他管理端口由服务器在内网访问，不应作为手机公网入口。
