-- Link widget rows to inline messages (InputWidgetMessageContent / InputSharedWidgetMessageContent).
ALTER TABLE widgets
    ADD COLUMN inline_message_id VARCHAR(255) NULL AFTER message_id,
    ADD UNIQUE KEY uq_widgets_inline (inline_message_id);
