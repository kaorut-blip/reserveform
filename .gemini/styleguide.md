# レビュー方針（Gemini Code Assist on GitHub）

このリポジトリは WordPress 用イベント予約プラグインです。仕様は `docs/design.md`、共通ルールは `AGENTS.md` にあります。

レビューは日本語で行い、次の観点を優先してください。

1. セキュリティ：入力の無害化、出力のエスケープ、`$wpdb->prepare()`、ノンス、REST APIの `permission_callback`、権限チェック
2. 二重予約の防止：予約保存時にロック内で残席を再計算しているか
3. 設計書との一致：定員（小学生以下は数えない）、締切、休日、状態遷移、メール送信のきっかけ
4. サイト固有の値（店舗名・連絡先・料金など）がハードコードされていないか
5. 画面の文字列が翻訳関数を通っているか（テキストドメイン `simple-event-booking`）
6. WordPress Coding Standards
