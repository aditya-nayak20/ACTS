INSERT INTO app_role_permission
  (user,status,created,created_at,modified,modified_at,`by`,role,permission_key)
VALUES
  (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,'admin','strategy.review'),
  (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,'admin','strategy.enable'),
  (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,'user','strategy.enable');
